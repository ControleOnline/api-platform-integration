<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullSyncApi;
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
 * Mercado Livre Full (Fulfillment): stock, age, costs and replenishment (api-platform-integration#431):
 * - GET  .../full/stock?item_id=|inventory_id=&conditions=      stock by inventory_id: available x not available (fora de venda);
 * - GET  .../full/operations?inventory_id=&date_from=&date_to=&type=&limit=&scroll=   stock operations (60 days per query, 12 months back);
 * - GET  .../full/operations/{operationId}                      one operation;
 * - GET  .../full/replenishment?country=&shipping_urgency=&product_tags=&limit=&offset=   replenishment planning of the seller;
 * - GET  .../full/replenishment/{userProductId}?country=        planning of one product;
 * - GET  .../full/report?...                                    planning + stock per product with totals (pending entry is an estimate);
 * - GET  .../full/age?inventory_id=&rates=                      ESTIMATED age by band (FIFO) and storage cost with the rates informed;
 * - POST .../full/sync {country}                                runs the replenishment sync into the ERP's Full warehouse; answers before/after.
 * All accept provider_id (company). Stock in Full never counts as sellable ERP stock.
 */
class FullController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_item_id', 'invalid_inventory_id', 'invalid_dates', 'period_too_old', 'period_too_long', 'invalid_type', 'invalid_scroll',
        'invalid_operation_id', 'invalid_user_product_id', 'invalid_country', 'invalid_urgency', 'invalid_product_tags', 'invalid_rates',
        'seller_not_configured',
    ];
    private const NOT_FOUND = ['item_not_found'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreFullApi $full,
        private readonly MercadoLivreFullSyncApi $sync,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/full/stock', name: 'marketplace_integrations_mercadolivre_full_stock', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function stock(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->full->getStock(
            $c,
            $this->optional($q->get('item_id')),
            $this->optional($q->get('inventory_id')),
            filter_var($q->get('conditions', true), FILTER_VALIDATE_BOOLEAN),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/operations', name: 'marketplace_integrations_mercadolivre_full_operations', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function operations(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->full->listOperations(
            $c,
            $this->sellerId($c),
            (string) $this->optional($q->get('inventory_id')),
            $this->optional($q->get('date_from')),
            $this->optional($q->get('date_to')),
            $this->optional($q->get('type')),
            (int) $q->get('limit', 100),
            $this->optional($q->get('scroll')),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/operations/{operationId}', name: 'marketplace_integrations_mercadolivre_full_operation', methods: ['GET'], requirements: ['operationId' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function operation(string $operationId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->full->getOperation($c, $operationId));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/replenishment', name: 'marketplace_integrations_mercadolivre_full_replenishment', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function replenishment(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->full->listReplenishment(
            $c,
            $this->sellerId($c),
            $this->optional($q->get('country')) ?? 'BR',
            $this->optional($q->get('shipping_urgency')),
            $this->optional($q->get('product_tags')),
            (int) $q->get('limit', 20),
            (int) $q->get('offset', 0),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/replenishment/{userProductId}', name: 'marketplace_integrations_mercadolivre_full_replenishment_product', methods: ['GET'], requirements: ['userProductId' => '[A-Z]+\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function replenishmentProduct(string $userProductId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->full->getReplenishment($c, $userProductId, $this->optional($request->query->get('country')) ?? 'BR'));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/report', name: 'marketplace_integrations_mercadolivre_full_report', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function report(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->full->report(
            $c,
            $this->sellerId($c),
            $this->optional($q->get('country')) ?? 'BR',
            $this->optional($q->get('shipping_urgency')),
            $this->optional($q->get('product_tags')),
            (int) $q->get('limit', 20),
            (int) $q->get('offset', 0),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/age', name: 'marketplace_integrations_mercadolivre_full_age', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function age(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->full->stockAge(
            $c,
            $this->sellerId($c),
            (string) $this->optional($q->get('inventory_id')),
            $q->all('rates') ?: $this->optional($q->get('rates')),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/full/sync', name: 'marketplace_integrations_mercadolivre_full_sync', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function syncReplenishment(Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->sync->sync($c, $this->optional($payload['country'] ?? null) ?? 'BR'));
    }

    private function sellerId(People $company): string
    {
        return (string) ($this->mercadoLivreService->getStoredIntegrationState($company)['user_id'] ?? '');
    }

    private function optional(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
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
        $result = $action($company);

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';
        if (in_array($error, self::BAD_REQUEST, true)) {
            return Response::HTTP_BAD_REQUEST;
        }

        return in_array($error, self::NOT_FOUND, true) ? Response::HTTP_NOT_FOUND : Response::HTTP_BAD_GATEWAY;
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
