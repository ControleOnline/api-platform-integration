<?php

namespace ControleOnline\Controller\Fulfillment;

use ControleOnline\Entity\People;
use ControleOnline\Service\Fulfillment\FulfillmentShipment;
use ControleOnline\Service\Fulfillment\FulfillmentShipmentService;
use ControleOnline\Service\Fulfillment\FulfillmentTermService;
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
 * Fulfillment shipments of any marketplace (ui-logistic#59). All routes accept provider_id (company).
 * - GET   /marketplace/integrations/fulfillment/marketplaces                     marketplaces and whether each has an integration yet;
 * - GET   .../fulfillment/shipments?marketplace=&bucket=in_progress|processed&date_from=&date_to=&limit=&offset=
 * - POST  .../fulfillment/shipments {marketplace, items:[{product_id, quantity, out_inventory_id?}], note?, external_code?}
 * - GET   .../fulfillment/shipments/{id}                                         shipment with the data of the printed documents;
 * - PATCH .../fulfillment/shipments/{id} {stage?, external_code?, note?, received?:[{product_id, quantity}], logistics?, invoice?}
 *   logistics: {pickup_date, pickup_window, destination_center, origin, transport: marketplace_pickup|own_delivery, volumes}
 *   invoice (transfer NF-e): {number, series, key, protocol, issued_at, xml_file_id, pdf_file_id, entry_authorization, entry_authorization_file_id}
 * - POST  .../fulfillment/shipments/{id}/term {courier?: {name, cpf, plate}}      courier pickup term (contract model), new version;
 * - GET   .../fulfillment/shipments/{id}/term                                last term (HTML) to print again;
 * - POST  .../fulfillment/shipments/{id}/term/signed {file_id}               signed term (photo/PDF) attached to the shipment;
 * - GET   .../fulfillment/scan?code=FULL-<id>-<n>-<total>                        box label scanned: shipment, "n de total" and NF-e;
 * - GET   .../fulfillment/suggestions?marketplace=mercadolivre&limit=&offset=   replenishment suggestion on our products;
 * - GET   .../fulfillment/history?marketplace=mercadolivre&date_from=&date_to=&offset=   receipts Mercado Livre already did.
 */
class FulfillmentController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_marketplace', 'marketplace_coming_soon', 'items_required', 'too_many_items', 'invalid_item', 'duplicated_item', 'product_not_found',
        'invalid_inventory', 'invalid_stage', 'invalid_transition', 'invalid_received', 'invalid_dates', 'period_too_old', 'period_too_long', 'invalid_date',
        'seller_not_configured', 'invalid_country', 'invalid_logistics', 'invalid_invoice', 'invalid_volume_code', 'volume_outdated', 'invalid_courier', 'term_missing_invoice', 'term_not_generated', 'term_too_many_versions',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly FulfillmentShipmentService $shipments,
        private readonly FulfillmentTermService $terms,
    ) {
    }

    #[Route('/marketplace/integrations/fulfillment/marketplaces', name: 'marketplace_integrations_fulfillment_marketplaces', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function marketplaces(): JsonResponse
    {
        return new JsonResponse(['success' => true, 'marketplaces' => FulfillmentShipment::marketplaces()]);
    }

    #[Route('/marketplace/integrations/fulfillment/shipments', name: 'marketplace_integrations_fulfillment_shipments', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function list(Request $request): JsonResponse
    {
        $q = $request->query;
        $marketplace = $this->optional($q->get('marketplace'));
        if ($marketplace !== null && ($marketplace = FulfillmentShipment::marketplace($marketplace)) === null) {
            return $this->error('invalid_marketplace', 'Marketplace desconhecido.');
        }
        $bucket = $this->optional($q->get('bucket'));
        if ($bucket !== null && !in_array($bucket, [FulfillmentShipment::BUCKET_IN_PROGRESS, FulfillmentShipment::BUCKET_PROCESSED], true)) {
            return $this->error('invalid_stage', 'bucket deve ser in_progress ou processed.');
        }
        $from = $this->date($q->get('date_from'));
        $to = $this->date($q->get('date_to'));
        if ($from === false || $to === false) {
            return $this->error('invalid_date', 'Datas devem ser AAAA-MM-DD.');
        }

        return $this->run($request, [], fn (People $c): array => $this->shipments->list($c, $marketplace, $bucket, $from, $to, (int) $q->get('limit', 20), (int) $q->get('offset', 0)));
    }

    #[Route('/marketplace/integrations/fulfillment/shipments', name: 'marketplace_integrations_fulfillment_shipment_create', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function create(Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->shipments->create($c, $payload, $this->actor()), Response::HTTP_CREATED);
    }

    #[Route('/marketplace/integrations/fulfillment/shipments/{id}', name: 'marketplace_integrations_fulfillment_shipment', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function show(int $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->shipments->detail($c, $id));
    }

    #[Route('/marketplace/integrations/fulfillment/shipments/{id}', name: 'marketplace_integrations_fulfillment_shipment_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function update(int $id, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->shipments->update($c, $id, $payload));
    }

    #[Route('/marketplace/integrations/fulfillment/shipments/{id}/term', name: 'marketplace_integrations_fulfillment_shipment_term', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function term(int $id, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->terms->generate($c, $id, $payload, $this->actor()), Response::HTTP_CREATED);
    }

    #[Route('/marketplace/integrations/fulfillment/shipments/{id}/term', name: 'marketplace_integrations_fulfillment_shipment_term_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function termShow(int $id, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->terms->show($c, $id));
    }

    #[Route('/marketplace/integrations/fulfillment/shipments/{id}/term/signed', name: 'marketplace_integrations_fulfillment_shipment_term_signed', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function termSigned(int $id, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->terms->attachSigned($c, $id, $payload['file_id'] ?? null));
    }

    #[Route('/marketplace/integrations/fulfillment/scan', name: 'marketplace_integrations_fulfillment_scan', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function scan(Request $request): JsonResponse
    {
        $code = $request->query->get('code');

        return $this->run($request, [], fn (People $c): array => $this->shipments->scan($c, $code));
    }

    #[Route('/marketplace/integrations/fulfillment/suggestions', name: 'marketplace_integrations_fulfillment_suggestions', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function suggestions(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->runMercadoLivre($request, fn (People $c, string $seller): array => $this->shipments->suggestions($c, $seller, (int) $q->get('limit', 20), (int) $q->get('offset', 0)));
    }

    #[Route('/marketplace/integrations/fulfillment/history', name: 'marketplace_integrations_fulfillment_history', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function history(Request $request): JsonResponse
    {
        $q = $request->query;
        $from = $this->date($q->get('date_from'));
        $to = $this->date($q->get('date_to'));
        if ($from === false || $to === false) {
            return $this->error('invalid_date', 'Datas devem ser AAAA-MM-DD.');
        }

        return $this->runMercadoLivre($request, fn (People $c, string $seller): array => $this->shipments->mercadoLivreHistory($c, $seller, $from, $to, (int) $q->get('offset', 0)));
    }

    private function runMercadoLivre(Request $request, callable $action): JsonResponse
    {
        $marketplace = FulfillmentShipment::marketplace($request->query->get('marketplace', 'mercadolivre'));
        if ($marketplace === null) {
            return $this->error('invalid_marketplace', 'Marketplace desconhecido.');
        }
        if ($marketplace !== 'mercadolivre') {
            return $this->error('marketplace_coming_soon', FulfillmentShipment::MARKETPLACES[$marketplace]['name'] . ' ainda não tem integração: em breve.');
        }

        return $this->run($request, [], function (People $c) use ($action): array {
            $state = $this->mercadoLivreService->getStoredIntegrationState($c);
            if (empty($state['connected'])) {
                return ['success' => false, 'error' => 'mercadolivre_not_connected', 'message' => 'Conecte o Mercado Livre para ver sugestões e histórico.'];
            }

            return $action($c, (string) ($state['user_id'] ?? ''));
        });
    }

    /** @param array<string, mixed> $payload */
    private function run(Request $request, array $payload, callable $action, int $okStatus = Response::HTTP_OK): JsonResponse
    {
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['success' => false, 'error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $action($company);
        if (!empty($result['success'])) {
            return new JsonResponse($result, $okStatus);
        }
        $error = $result['error'] ?? '';
        $status = match (true) {
            $error === 'shipment_not_found', $error === 'term_not_generated' => Response::HTTP_NOT_FOUND,
            $error === 'mercadolivre_not_connected' => Response::HTTP_CONFLICT,
            in_array($error, self::BAD_REQUEST, true) => Response::HTTP_BAD_REQUEST,
            default => Response::HTTP_BAD_GATEWAY,
        };

        return new JsonResponse($result, $status);
    }

    private function error(string $error, string $message): JsonResponse
    {
        return new JsonResponse(['success' => false, 'error' => $error, 'message' => $message], Response::HTTP_BAD_REQUEST);
    }

    /** @return string|null|false null when empty, false when malformed */
    private function date(mixed $value): string|null|false
    {
        $value = $this->optional($value);

        return $value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : false;
    }

    private function optional(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function actor(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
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
        $userPeople = $this->actor();
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }
}
