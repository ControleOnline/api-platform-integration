<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotionsApi;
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
 * Seller promotions of Mercado Livre (api-platform-integration#429):
 * - GET    .../promotions                                  promotions and campaigns of the seller;
 * - GET    .../promotions/{promotionId}?promotion_type=    detail (+ items, status=candidate = eligible items);
 * - POST   .../promotions                                  manual seller campaign {name, start_date, finish_date};
 * - GET    .../items/{itemId}/promotions                   promotions of a listing, with reference/credibility prices;
 * - POST   .../items/{itemId}/promotions                   join / individual discount; answers before/after;
 * - DELETE .../items/{itemId}/promotions?promotion_type=   leave; answers before/after.
 */
class PromotionsController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_item_id', 'invalid_promotion_id', 'invalid_promotion_type', 'invalid_status', 'invalid_search_after', 'invalid_name',
        'invalid_dates', 'period_too_long', 'unsupported_promotion_type', 'invalid_deal_price', 'invalid_top_deal_price',
        'discount_out_of_range', 'price_not_a_discount', 'price_not_credible', 'price_below_minimum', 'seller_not_configured',
    ];
    private const CONFLICT = ['not_candidate', 'not_in_promotion', 'already_has_discount', 'duplicate_name', 'unknown_reference_price'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivrePromotionsApi $promotions,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/promotions', name: 'marketplace_integrations_mercadolivre_promotions', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function list(Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->promotions->listPromotions($c, $seller));
    }

    #[Route('/marketplace/integrations/mercadolivre/promotions/{promotionId}', name: 'marketplace_integrations_mercadolivre_promotion', methods: ['GET'], requirements: ['promotionId' => '[A-Za-z0-9][A-Za-z0-9_-]{2,63}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function detail(string $promotionId, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->promotions->getPromotion(
            $c,
            $promotionId,
            (string) $q->get('promotion_type', ''),
            $q->get('items', '1') !== '0',
            $q->has('status') ? (string) $q->get('status') : null,
            $q->has('item_id') ? (string) $q->get('item_id') : null,
            (int) $q->get('limit', 50),
            $q->has('search_after') ? (string) $q->get('search_after') : null,
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/promotions', name: 'marketplace_integrations_mercadolivre_promotion_create', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function create(Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->promotions->createCampaign(
            $c,
            $seller,
            is_string($payload['name'] ?? null) ? $payload['name'] : '',
            $payload['start_date'] ?? null,
            $payload['finish_date'] ?? null,
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/promotions', name: 'marketplace_integrations_mercadolivre_item_promotions', methods: ['GET'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function itemPromotions(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->promotions->getItemPromotions($c, $itemId));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/promotions', name: 'marketplace_integrations_mercadolivre_item_promotion_join', methods: ['POST'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function join(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->promotions->join($c, $itemId, $payload));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/promotions', name: 'marketplace_integrations_mercadolivre_item_promotion_leave', methods: ['DELETE'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function leave(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $type = (string) ($payload['promotion_type'] ?? $request->query->get('promotion_type', ''));
        $id = $payload['promotion_id'] ?? $request->query->get('promotion_id');

        return $this->run($request, $payload, fn (People $c): array => $this->promotions->leave($c, $itemId, $type, is_string($id) ? $id : null));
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

        return in_array($error, self::BAD_REQUEST, true)
            ? Response::HTTP_BAD_REQUEST
            : (in_array($error, self::CONFLICT, true) ? Response::HTTP_CONFLICT : Response::HTTP_BAD_GATEWAY);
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
