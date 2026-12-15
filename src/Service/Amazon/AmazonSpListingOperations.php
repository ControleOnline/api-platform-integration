<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\AmazonSpService;

/**
 * Catalog, listings, offers and FBA inventory of the connected seller.
 * Writes go through the Listings Items API (JSON schema patches) and are audited.
 *
 * @see https://developer-docs.amazon.com/sp-api/docs/listings-items-api-v2021-08-01-reference
 */
class AmazonSpListingOperations
{
    private const LISTINGS = '/listings/2021-08-01/items/';
    private const DEFAULT_PRODUCT_TYPE = 'PRODUCT';

    public function __construct(
        private readonly AmazonSpService $amazonSpService,
        private readonly AmazonSpWriteAudit $audit,
    ) {
    }

    public function searchListings(People $company, ?string $pageToken = null, int $pageSize = 20): array
    {
        $result = $this->amazonSpService->call($company, 'GET', self::LISTINGS . rawurlencode($this->sellerId($company)), [
            'query' => [
                'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
                'includedData' => ['summaries', 'fulfillmentAvailability'],
                'pageSize' => max(1, min(20, $pageSize)),
                'pageToken' => $pageToken,
            ],
        ]);

        return $this->respond($result, fn (array $data): array => [
            'items' => array_map([$this, 'summarizeListing'], is_array($data['items'] ?? null) ? $data['items'] : []),
            'next_page_token' => $data['pagination']['nextToken'] ?? null,
            'total' => $data['numberOfResults'] ?? null,
        ]);
    }

    public function getListing(People $company, string $sku): array
    {
        $result = $this->fetchListing($company, $sku, ['summaries', 'attributes', 'offers', 'fulfillmentAvailability', 'issues']);

        return $this->respond($result, fn (array $data): array => ['listing' => $this->summarizeListing($data) + [
            'offers' => $data['offers'] ?? [],
            'issues' => $data['issues'] ?? [],
        ]]);
    }

    public function searchCatalog(People $company, string $keywords, int $pageSize = 10): array
    {
        $result = $this->amazonSpService->call($company, 'GET', '/catalog/2022-04-01/items', [
            'query' => [
                'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
                'keywords' => trim($keywords),
                'includedData' => ['summaries', 'identifiers'],
                'pageSize' => max(1, min(20, $pageSize)),
            ],
        ]);

        return $this->respond($result, fn (array $data): array => [
            'items' => array_map(static fn (array $item): array => [
                'asin' => $item['asin'] ?? null,
                'title' => $item['summaries'][0]['itemName'] ?? null,
                'brand' => $item['summaries'][0]['brand'] ?? null,
            ], is_array($data['items'] ?? null) ? $data['items'] : []),
        ]);
    }

    /** FBA inventory summaries (only for sellers using Fulfillment by Amazon). */
    public function getInventorySummaries(People $company, array $skus = [], ?string $nextToken = null): array
    {
        $marketplaceId = $this->amazonSpService->marketplaceIds($company)[0];
        $result = $this->amazonSpService->call($company, 'GET', '/fba/inventory/v1/summaries', [
            'query' => [
                'granularityType' => 'Marketplace',
                'granularityId' => $marketplaceId,
                'marketplaceIds' => $marketplaceId,
                'details' => 'true',
                'sellerSkus' => array_slice(array_values($skus), 0, 50),
                'nextToken' => $nextToken,
            ],
        ]);

        return $this->respond($result, fn (array $data): array => [
            'summaries' => array_map(static fn (array $row): array => [
                'sku' => $row['sellerSku'] ?? null,
                'asin' => $row['asin'] ?? null,
                'fulfillable_quantity' => $row['inventoryDetails']['fulfillableQuantity'] ?? null,
                'total_quantity' => $row['totalQuantity'] ?? null,
            ], is_array($data['payload']['inventorySummaries'] ?? null) ? $data['payload']['inventorySummaries'] : []),
            'next_token' => $data['pagination']['nextToken'] ?? null,
        ]);
    }

    /** Sets the merchant-fulfilled (DEFAULT channel) quantity of one SKU. */
    public function updateQuantity(People $company, string $sku, int $quantity): array
    {
        if ($quantity < 0) {
            return ['success' => false, 'error' => 'invalid_quantity'];
        }

        return $this->patch($company, $sku, 'update_quantity', [[
            'op' => 'replace',
            'path' => '/attributes/fulfillment_availability',
            'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $quantity]],
        ]], ['quantity' => $quantity]);
    }

    public function updatePrice(People $company, string $sku, float $amount, string $currency = 'BRL'): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'invalid_price'];
        }
        $marketplaceId = $this->amazonSpService->marketplaceIds($company)[0];

        return $this->patch($company, $sku, 'update_price', [[
            'op' => 'replace',
            'path' => '/attributes/purchasable_offer',
            'value' => [[
                'marketplace_id' => $marketplaceId,
                'currency' => strtoupper($currency),
                'our_price' => [['schedule' => [['value_with_tax' => round($amount, 2)]]]],
            ]],
        ]], ['amount' => round($amount, 2), 'currency' => strtoupper($currency)]);
    }

    private function patch(People $company, string $sku, string $operation, array $patches, array $auditData): array
    {
        $sku = trim($sku);
        if ($sku === '') {
            return ['success' => false, 'error' => 'missing_sku'];
        }
        $current = $this->fetchListing($company, $sku, ['summaries']);
        $productType = (string) ($current['data']['summaries'][0]['productType'] ?? '') ?: self::DEFAULT_PRODUCT_TYPE;
        $result = $this->amazonSpService->call($company, 'PATCH', $this->listingPath($company, $sku), [
            'query' => ['marketplaceIds' => $this->amazonSpService->marketplaceIds($company)],
            'json' => ['productType' => $productType, 'patches' => $patches],
        ]);
        $response = $this->respond($result, static fn (array $data): array => [
            'sku' => $sku,
            'submission_id' => $data['submissionId'] ?? null,
            'status' => $data['status'] ?? null,
            'issues' => $data['issues'] ?? [],
        ]);
        $this->audit->record($company, $operation, ['sku' => $sku] + $auditData, $response);

        return $response;
    }

    private function fetchListing(People $company, string $sku, array $includedData): array
    {
        return $this->amazonSpService->call($company, 'GET', $this->listingPath($company, trim($sku)), [
            'query' => [
                'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
                'includedData' => $includedData,
            ],
        ]);
    }

    private function listingPath(People $company, string $sku): string
    {
        return self::LISTINGS . rawurlencode($this->sellerId($company)) . '/' . rawurlencode($sku);
    }

    private function sellerId(People $company): string
    {
        return $this->amazonSpService->sellerId($company);
    }

    private function summarizeListing(array $item): array
    {
        $summary = is_array($item['summaries'][0] ?? null) ? $item['summaries'][0] : [];

        return [
            'sku' => $item['sku'] ?? null,
            'asin' => $summary['asin'] ?? null,
            'title' => $summary['itemName'] ?? null,
            'product_type' => $summary['productType'] ?? null,
            'status' => $summary['status'] ?? [],
            'fulfillment_availability' => $item['fulfillmentAvailability'] ?? [],
        ];
    }

    private function respond(array $result, callable $map): array
    {
        if (empty($result['success'])) {
            return ['success' => false, 'error' => $result['error'] ?? 'request_failed', 'message' => $result['message'] ?? null];
        }

        return ['success' => true] + $map($result['data']);
    }
}
