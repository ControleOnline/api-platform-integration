<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreSalesApi;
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
 * Orders, packs, shipments/labels, feedback and billing of Mercado Livre (api-platform-integration#434). The orders sync,
 * the label cache/printing (ShippingLabelController, .../shipments/pending|labels|scan) and the order finance
 * (.../orders/{id}/finance, #407) already exist and are not repeated here:
 * - GET  .../orders/{id}                       order without buyer data (status, cancel detail, items, payments, ids);
 * - GET  .../orders/{id}/payments | discounts | shipments | feedback;
 * - GET  .../packs/{packId} | .../packs/{packId}/notes;      POST .../packs/{packId}/notes {note};
 * - GET  .../shipments/{shipmentId}            shipment (status, tracking, costs, destination city/state);
 * - POST .../shipments/{shipmentId}/label {response_type}   downloads the label (Mercado Livre marks it printed): before/after;
 * - POST .../orders/{id}/feedback {fulfilled, rating, message?, reason?, restock_item?, confirm: true}   once only;
 * - POST .../orders/{id}/feedback/reply {reply};
 * - GET  .../billing/periods | billing/periods/{key}/payments | billing/payments/{paymentId}/charges.
 */
class SalesController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_order_id', 'invalid_pack_id', 'invalid_shipment_id', 'invalid_note', 'invalid_response_type', 'invalid_fulfilled', 'invalid_rating',
        'invalid_message', 'invalid_reason', 'invalid_restock_item', 'invalid_reply', 'invalid_period_key', 'invalid_payment_id', 'confirmation_required',
        'seller_not_configured',
    ];
    private const CONFLICT = ['feedback_exists', 'feedback_not_found', 'reply_exists', 'label_not_available', 'label_too_large'];
    private const NOT_FOUND = ['order_not_found', 'pack_not_found', 'shipment_not_found'];

    private const BASE = '/marketplace/integrations/mercadolivre';
    private const ID = ['id' => '\d{1,20}'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreSalesApi $sales,
    ) {}

    #[Route(self::BASE . '/orders/{id}', name: 'marketplace_integrations_mercadolivre_sales_order', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function order(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getOrder($c, $s, $id));
    }

    #[Route(self::BASE . '/orders/{id}/payments', name: 'marketplace_integrations_mercadolivre_sales_order_payments', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function payments(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getOrderPayments($c, $s, $id));
    }

    #[Route(self::BASE . '/orders/{id}/discounts', name: 'marketplace_integrations_mercadolivre_sales_order_discounts', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function discounts(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getOrderDiscounts($c, $s, $id));
    }

    #[Route(self::BASE . '/orders/{id}/shipments', name: 'marketplace_integrations_mercadolivre_sales_order_shipments', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function orderShipments(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getOrderShipments($c, $s, $id));
    }

    #[Route(self::BASE . '/orders/{id}/feedback', name: 'marketplace_integrations_mercadolivre_sales_order_feedback', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function feedback(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getOrderFeedback($c, $s, $id));
    }

    #[Route(self::BASE . '/orders/{id}/feedback', name: 'marketplace_integrations_mercadolivre_sales_order_feedback_send', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function sendFeedback(string $id, Request $request): JsonResponse
    {
        $p = $this->payload($request);

        return $this->run($request, $p, fn (People $c, string $s): array => $this->sales->sendOrderFeedback($c, $s, $id, $p['fulfilled'] ?? null, $p['rating'] ?? null, $p['message'] ?? null, $p['reason'] ?? null, $p['restock_item'] ?? null, ($p['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/orders/{id}/feedback/reply', name: 'marketplace_integrations_mercadolivre_sales_order_feedback_reply', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function replyFeedback(string $id, Request $request): JsonResponse
    {
        $p = $this->payload($request);

        return $this->run($request, $p, fn (People $c, string $s): array => $this->sales->replyOrderFeedback($c, $s, $id, $p['reply'] ?? null));
    }

    #[Route(self::BASE . '/packs/{id}', name: 'marketplace_integrations_mercadolivre_sales_pack', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function pack(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getPack($c, $s, $id));
    }

    #[Route(self::BASE . '/packs/{id}/notes', name: 'marketplace_integrations_mercadolivre_sales_pack_notes', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function packNotes(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->listPackNotes($c, $s, $id));
    }

    #[Route(self::BASE . '/packs/{id}/notes', name: 'marketplace_integrations_mercadolivre_sales_pack_note_add', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function addPackNote(string $id, Request $request): JsonResponse
    {
        $p = $this->payload($request);

        return $this->run($request, $p, fn (People $c, string $s): array => $this->sales->addPackNote($c, $s, $id, $p['note'] ?? null));
    }

    #[Route(self::BASE . '/shipments/{id}', name: 'marketplace_integrations_mercadolivre_sales_shipment', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function shipment(string $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getShipment($c, $s, $id));
    }

    #[Route(self::BASE . '/shipments/{id}/label', name: 'marketplace_integrations_mercadolivre_sales_shipment_label', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function label(string $id, Request $request): JsonResponse
    {
        $p = $this->payload($request);

        return $this->run($request, $p, fn (People $c, string $s): array => $this->sales->getShipmentLabel($c, $s, $id, $p['response_type'] ?? 'pdf'));
    }

    #[Route(self::BASE . '/billing/periods', name: 'marketplace_integrations_mercadolivre_billing_periods', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function billingPeriods(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->listBillingPeriods($c, (int) $q->get('limit', 12), (int) $q->get('offset', 0)));
    }

    #[Route(self::BASE . '/billing/periods/{key}/payments', name: 'marketplace_integrations_mercadolivre_billing_payments', methods: ['GET'], requirements: ['key' => '[0-9-]{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function billingPayments(string $key, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getBillingPayments($c, $key, (int) $q->get('limit', 50), (int) $q->get('offset', 0)));
    }

    #[Route(self::BASE . '/billing/payments/{paymentId}/charges', name: 'marketplace_integrations_mercadolivre_billing_payment_charges', methods: ['GET'], requirements: ['paymentId' => '[A-Za-z0-9_-]{1,40}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function billingCharges(string $paymentId, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $s): array => $this->sales->getBillingPaymentCharges($c, $paymentId, (int) $q->get('limit', 100), (int) $q->get('offset', 0)));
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
