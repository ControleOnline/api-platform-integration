<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Amazon;

use ControleOnline\Controller\Catalog\RunsCatalogEndpoint;
use ControleOnline\Service\ApiCatalog\AmazonApiCatalog;
use ControleOnline\Service\McpAmazonProviderInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Listings, stock and orders of the company's Amazon seller; the provider checks the company (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
#[Route(AmazonApiCatalog::BASE)]
final class SellerController
{
    use RunsCatalogEndpoint;

    public function __construct(
        private readonly McpAmazonProviderInterface $amazon,
        private readonly AmazonApiCatalog $catalog,
    ) {
    }

    #[Route('/connection', name: 'marketplace_amazon_connection', methods: ['GET'])]
    public function connection(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/connection', fn (array $in): array => $this->amazon->getStatus($in['company_id']));
    }

    #[Route('/orders', name: 'marketplace_amazon_orders', methods: ['GET'])]
    public function orders(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/orders', fn (array $in): array => $this->amazon->listOrders(
            $in['company_id'],
            $in['created_after'] ?? null,
            $in['next_token'] ?? null,
            $in['limit'] ?? 50,
            $in['statuses'] ?? []
        ));
    }

    #[Route('/orders/{order_id}', name: 'marketplace_amazon_order', methods: ['GET'])]
    public function order(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/orders/{order_id}', fn (array $in): array => $this->amazon->getOrder($in['company_id'], $in['order_id']));
    }

    #[Route('/listings', name: 'marketplace_amazon_listings', methods: ['GET'])]
    public function listings(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/listings', fn (array $in): array => $this->amazon->searchListings(
            $in['company_id'],
            $in['page_token'] ?? null,
            $in['page_size'] ?? 20
        ));
    }

    #[Route('/listing', name: 'marketplace_amazon_listing', methods: ['GET'])]
    public function listing(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/listing', fn (array $in): array => $this->amazon->getListing($in['company_id'], $in['sku']));
    }

    #[Route('/catalog', name: 'marketplace_amazon_catalog', methods: ['GET'])]
    public function searchCatalog(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/catalog', fn (array $in): array => $this->amazon->searchCatalog($in['company_id'], $in['keywords']));
    }

    #[Route('/inventory', name: 'marketplace_amazon_inventory', methods: ['GET'])]
    public function inventory(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/inventory', fn (array $in): array => $this->amazon->getInventory(
            $in['company_id'],
            array_values(array_filter($in['skus'] ?? [])),
            $in['next_token'] ?? null
        ));
    }

    #[Route('/feeds/{feed_id}', name: 'marketplace_amazon_feed', methods: ['GET'])]
    public function feed(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . AmazonApiCatalog::BASE . '/feeds/{feed_id}', fn (array $in): array => $this->amazon->getFeed($in['company_id'], $in['feed_id']));
    }

    #[Route('/orders/import', name: 'marketplace_amazon_orders_import', methods: ['POST'])]
    public function importOrders(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'POST ' . AmazonApiCatalog::BASE . '/orders/import', fn (array $in): array => $this->amazon->importOrders(
            $in['company_id'],
            $in['created_after'] ?? null,
            $in['limit'] ?? 20
        ));
    }

    #[Route('/listing/quantity', name: 'marketplace_amazon_listing_quantity', methods: ['PUT'])]
    public function quantity(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'PUT ' . AmazonApiCatalog::BASE . '/listing/quantity', fn (array $in): array => $this->amazon->updateListingQuantity($in['company_id'], $in['sku'], $in['quantity']));
    }

    #[Route('/listing/price', name: 'marketplace_amazon_listing_price', methods: ['PUT'])]
    public function price(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'PUT ' . AmazonApiCatalog::BASE . '/listing/price', fn (array $in): array => $this->amazon->updateListingPrice(
            $in['company_id'],
            $in['sku'],
            (float) $in['amount'],
            strtoupper($in['currency'] ?? 'BRL')
        ));
    }

    #[Route('/stock/sync', name: 'marketplace_amazon_stock_sync', methods: ['POST'])]
    public function syncStock(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'POST ' . AmazonApiCatalog::BASE . '/stock/sync', fn (array $in): array => $this->amazon->syncStock(
            $in['company_id'],
            array_values(array_filter($in['skus'] ?? [])),
            $in['limit'] ?? 500
        ));
    }
}
