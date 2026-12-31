<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Shopee;

use ControleOnline\Service\ApiCatalog\EndpointInput;
use ControleOnline\Service\ApiCatalog\ShopeeApiCatalog;
use ControleOnline\Service\McpShopeeProviderInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Products, stock and orders of the company's Shopee shop (api-community#1144). The provider re-checks that the
 * user belongs to company_id and that the company has its own shop connection.
 */
#[IsGranted('ROLE_HUMAN')]
#[Route(ShopeeApiCatalog::BASE)]
final class ShopController
{
    public function __construct(
        private readonly McpShopeeProviderInterface $shopee,
        private readonly ShopeeApiCatalog $catalog,
    ) {
    }

    #[Route('/connection', name: 'marketplace_shopee_connection', methods: ['GET'])]
    public function connection(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /connection', fn (array $in): array => $this->shopee->getStatus($in['company_id']));
    }

    #[Route('/items', name: 'marketplace_shopee_items', methods: ['GET'])]
    public function items(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /items', fn (array $in): array => $this->shopee->listItems(
            $in['company_id'],
            $in['offset'] ?? 0,
            $in['page_size'] ?? 50,
            $in['statuses'] ?? []
        ));
    }

    #[Route('/items/{item_id}', name: 'marketplace_shopee_item', methods: ['GET'])]
    public function item(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /items/{item_id}', fn (array $in): array => $this->shopee->getItem($in['company_id'], $in['item_id']));
    }

    #[Route('/orders', name: 'marketplace_shopee_orders', methods: ['GET'])]
    public function orders(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /orders', fn (array $in): array => $this->shopee->listOrders(
            $in['company_id'],
            $in['created_from'] ?? null,
            $in['created_to'] ?? null,
            $in['cursor'] ?? null,
            $in['page_size'] ?? 50,
            $in['status'] ?? null
        ));
    }

    #[Route('/orders/{order_sn}', name: 'marketplace_shopee_order', methods: ['GET'])]
    public function order(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /orders/{order_sn}', fn (array $in): array => $this->shopee->getOrder($in['company_id'], $in['order_sn']));
    }

    #[Route('/orders/{order_sn}/tracking', name: 'marketplace_shopee_order_tracking', methods: ['GET'])]
    public function tracking(Request $request): JsonResponse
    {
        return $this->run($request, 'GET /orders/{order_sn}/tracking', fn (array $in): array => $this->shopee->getTrackingNumber(
            $in['company_id'],
            $in['order_sn'],
            $in['package_number'] ?? null
        ));
    }

    #[Route('/orders/import', name: 'marketplace_shopee_orders_import', methods: ['POST'])]
    public function importOrders(Request $request): JsonResponse
    {
        return $this->run($request, 'POST /orders/import', fn (array $in): array => $this->shopee->importOrders(
            $in['company_id'],
            $in['created_from'] ?? null,
            $in['limit'] ?? 50
        ));
    }

    #[Route('/items/{item_id}/stock', name: 'marketplace_shopee_item_stock', methods: ['PUT'])]
    public function stock(Request $request): JsonResponse
    {
        return $this->run($request, 'PUT /items/{item_id}/stock', fn (array $in): array => $this->shopee->updateStock(
            $in['company_id'],
            $in['item_id'],
            $in['model_id'] ?? 0,
            $in['stock']
        ));
    }

    #[Route('/items/{item_id}/price', name: 'marketplace_shopee_item_price', methods: ['PUT'])]
    public function price(Request $request): JsonResponse
    {
        return $this->run($request, 'PUT /items/{item_id}/price', fn (array $in): array => $this->shopee->updatePrice(
            $in['company_id'],
            $in['item_id'],
            $in['model_id'] ?? 0,
            (float) $in['price']
        ));
    }

    #[Route('/items/{item_id}', name: 'marketplace_shopee_item_update', methods: ['PATCH'])]
    public function updateItem(Request $request): JsonResponse
    {
        return $this->run($request, 'PATCH /items/{item_id}', function (array $in): array {
            $fields = array_intersect_key($in, ['item_name' => 1, 'item_sku' => 1, 'description' => 1]);
            if ($fields === []) {
                throw new \InvalidArgumentException('item_name, item_sku or description is required');
            }

            return $this->shopee->updateItem($in['company_id'], $in['item_id'], $fields);
        });
    }

    #[Route('/stock/sync', name: 'marketplace_shopee_stock_sync', methods: ['POST'])]
    public function syncStock(Request $request): JsonResponse
    {
        return $this->run($request, 'POST /stock/sync', fn (array $in): array => $this->shopee->syncStock(
            $in['company_id'],
            array_values(array_filter($in['skus'] ?? [])),
            $in['limit'] ?? 500
        ));
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $action */
    private function run(Request $request, string $endpoint, \Closure $action): JsonResponse
    {
        $declaration = $this->catalog->endpoints()[str_replace(' ', ' ' . ShopeeApiCatalog::BASE, $endpoint)];
        try {
            return new JsonResponse($action(EndpointInput::read($request, $declaration)));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }
    }
}
