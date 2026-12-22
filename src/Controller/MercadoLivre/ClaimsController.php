<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreClaimsApi;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Claims (reclamações) and returns (devoluções) of Mercado Livre (api-platform-integration#433):
 * - GET  .../claims?status=&type=&stage=&order_id=&pack_id=&limit=&offset=     claims of the seller (as respondent);
 * - GET  .../claims/{claimId}                                                  claim, detail, available seller actions, reputation impact;
 * - GET  .../claims/{claimId}/messages | evidences | history | resolutions     messages, shipping evidence, action/status timeline, expected resolutions and partial refund offers;
 * - GET  .../claims/{claimId}/return | return/reasons                          the linked return (shipments, reviews, cost) and the failed-review reasons;
 * - POST .../claims/{claimId}/messages {receiver_role, text}                   message to the buyer (complainant) or the mediator; replies before/after;
 * - POST .../claims/{claimId}/dispute                                          asks for mediation; replies before/after;
 * - POST .../claims/{claimId}/refund {confirm: true}                           full refund; replies before/after;
 * - POST .../claims/{claimId}/partial-refund {percentage, confirm: true}       partial refund offer; replies before/after;
 * - POST .../claims/{claimId}/allow-return                                     accepts the return; replies before/after;
 * - POST .../claims/{claimId}/evidences {type, shipping_method, ..., confirm: true}  shipping proof or promise; replies before/after;
 * - POST .../claims/{claimId}/return/review {reason?, message?, attachments?, order_id?, confirm: true}  return review (no reason = OK).
 */
class ClaimsController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_status', 'invalid_type', 'invalid_stage', 'invalid_order_id', 'invalid_pack_id', 'invalid_claim_id', 'invalid_receiver', 'invalid_text',
        'invalid_percentage', 'percentage_not_offered', 'percentage_below_minimum', 'invalid_attachments', 'invalid_date', 'invalid_shipping_method',
        'invalid_shipping_company_name', 'invalid_date_shipped', 'invalid_destination_agency', 'invalid_receiver_name', 'invalid_receiver_email',
        'invalid_receiver_id', 'invalid_tracking_number', 'invalid_date_delivered', 'invalid_reason', 'attachments_required', 'confirmation_required',
        'seller_not_configured',
    ];
    private const CONFLICT = ['claim_closed', 'action_not_available', 'offers_unavailable', 'reasons_unavailable', 'return_not_found'];
    private const NOT_FOUND = ['claim_not_found'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreClaimsApi $claims,
    ) {}

    private const BASE = '/marketplace/integrations/mercadolivre/claims';
    private const ID = ['claimId' => '\d{1,20}'];

    #[Route(self::BASE, name: 'marketplace_integrations_mercadolivre_claims', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function list(Request $request): JsonResponse
    {
        $q = $request->query;
        $opt = static fn (string $k): ?string => $q->has($k) ? (string) $q->get($k) : null;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->listClaims($c, $seller, $opt('status'), $opt('type'), $opt('stage'), $opt('order_id'), $opt('pack_id'), (int) $q->get('limit', 30), (int) $q->get('offset', 0)));
    }

    #[Route(self::BASE . '/{claimId}', name: 'marketplace_integrations_mercadolivre_claim', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function claim(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaim($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/messages', name: 'marketplace_integrations_mercadolivre_claim_messages', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function messages(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaimMessages($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/messages', name: 'marketplace_integrations_mercadolivre_claim_message_send', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function sendMessage(string $claimId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->claims->sendClaimMessage($c, $seller, $claimId, $payload['receiver_role'] ?? null, $payload['text'] ?? null));
    }

    #[Route(self::BASE . '/{claimId}/evidences', name: 'marketplace_integrations_mercadolivre_claim_evidences', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function evidences(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaimEvidences($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/evidences', name: 'marketplace_integrations_mercadolivre_claim_evidence_add', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function addEvidence(string $claimId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->claims->addShippingEvidence($c, $seller, $claimId, $payload, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{claimId}/history', name: 'marketplace_integrations_mercadolivre_claim_history', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function history(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaimHistory($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/resolutions', name: 'marketplace_integrations_mercadolivre_claim_resolutions', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function resolutions(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaimResolutions($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/return', name: 'marketplace_integrations_mercadolivre_claim_return', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function claimReturn(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->getClaimReturn($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/return/reasons', name: 'marketplace_integrations_mercadolivre_claim_return_reasons', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function returnReasons(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->claims->listReturnReasons($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/return/review', name: 'marketplace_integrations_mercadolivre_claim_return_review', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function reviewReturn(string $claimId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->claims->reviewReturn($c, $seller, $claimId, $payload, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{claimId}/dispute', name: 'marketplace_integrations_mercadolivre_claim_dispute', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function dispute(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, $this->payload($request), fn (People $c, string $seller): array => $this->claims->openDispute($c, $seller, $claimId));
    }

    #[Route(self::BASE . '/{claimId}/refund', name: 'marketplace_integrations_mercadolivre_claim_refund', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function refund(string $claimId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->claims->refund($c, $seller, $claimId, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{claimId}/partial-refund', name: 'marketplace_integrations_mercadolivre_claim_partial_refund', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function partialRefund(string $claimId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->claims->partialRefund($c, $seller, $claimId, $payload['percentage'] ?? null, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{claimId}/allow-return', name: 'marketplace_integrations_mercadolivre_claim_allow_return', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function allowReturn(string $claimId, Request $request): JsonResponse
    {
        return $this->run($request, $this->payload($request), fn (People $c, string $seller): array => $this->claims->allowReturn($c, $seller, $claimId));
    }

    /** @param array<string, mixed> $payload */
    private function run(Request $request, array $payload, callable $action): JsonResponse
    {
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);
        if (empty($state['connected'])) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $result = $action($company, (string) ($state['user_id'] ?? ''));

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';

        return match (true) {
            in_array($error, self::BAD_REQUEST, true) => Response::HTTP_BAD_REQUEST,
            in_array($error, self::NOT_FOUND, true) => Response::HTTP_NOT_FOUND,
            in_array($error, self::CONFLICT, true) => Response::HTTP_CONFLICT,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function resolveCompany(Request $request, array $payload): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$companyId) {
            return null;
        }

        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }
}
