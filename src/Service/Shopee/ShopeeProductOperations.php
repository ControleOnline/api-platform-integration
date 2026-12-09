<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\ShopeeService;

/**
 * Products, variations (models), price and stock of the connected shop.
 * Writes are absolute values (set stock/price), so repeating one is idempotent; all are audited.
 *
 * Creating listings (add_item) is intentionally not offered: it needs category
 * attributes, uploaded images and logistics channels per item.
 *
 * @see https://open.shopee.com/documents/v2/v2.product.get_item_list
 */
class ShopeeProductOperations
{
    private const BASE = '/api/v2/product/';
    public const ITEM_STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING', 'SELLER_DELETE', 'SHOPEE_DELETE'];
    private const BASE_INFO_BATCH = 50;
    private const MAX_PAGE_SIZE = 100;

    public function __construct(
        private readonly ShopeeService $shopeeService,
        private readonly ShopeeWriteAudit $audit,
    ) {
    }

    public function listItems(People $company, int $offset = 0, int $pageSize = 50, array $statuses = []): array
    {
        $statuses = array_values(array_intersect(array_map('strtoupper', $statuses), self::ITEM_STATUSES)) ?: ['NORMAL'];
        $list = $this->shopeeService->call($company, 'GET', self::BASE . 'get_item_list', ['query' => [
            'offset' => max(0, $offset),
            'page_size' => max(1, min(self::MAX_PAGE_SIZE, $pageSize)),
            'item_status' => $statuses,
        ]]);
        if (empty($list['success'])) {
            return $this->failure($list);
        }
        $response = $this->responseOf($list);
        $ids = array_map(static fn (array $row): int => (int) ($row['item_id'] ?? 0), $this->rows($response, 'item'));
        $items = $this->baseInfo($company, $ids);
        if ($items === null) {
            return ['success' => false, 'error' => 'item_base_info_failed'];
        }

        return [
            'success' => true,
            'items' => array_map([$this, 'summarizeItem'], $items),
            'total' => $response['total_count'] ?? null,
            'has_next_page' => (bool) ($response['has_next_page'] ?? false),
            'next_offset' => $response['next_offset'] ?? null,
        ];
    }

    public function getItem(People $company, int $itemId): array
    {
        if ($itemId <= 0) {
            return ['success' => false, 'error' => 'invalid_item_id'];
        }
        $items = $this->baseInfo($company, [$itemId]);
        if ($items === null) {
            return ['success' => false, 'error' => 'item_base_info_failed'];
        }
        if ($items === []) {
            return ['success' => false, 'error' => 'item_not_found'];
        }
        $item = $this->summarizeItem($items[0]);
        if (!empty($item['has_model'])) {
            $models = $this->models($company, $itemId);
            if ($models === null) {
                return ['success' => false, 'error' => 'model_list_failed'];
            }
            $item['models'] = $models;
        }

        return ['success' => true, 'item' => $item];
    }

    /** Sets the seller stock of one item (model_id 0) or one variation. */
    public function updateStock(People $company, int $itemId, int $modelId, int $stock): array
    {
        if ($itemId <= 0 || $modelId < 0) {
            return ['success' => false, 'error' => 'invalid_item_id'];
        }
        if ($stock < 0) {
            return ['success' => false, 'error' => 'invalid_stock'];
        }

        return $this->updateStockList($company, $itemId, [$modelId => $stock], 'update_stock');
    }

    /** @param array<int, int> $stocks model_id => stock (model_id 0 = item without variations) */
    public function updateStockList(People $company, int $itemId, array $stocks, string $operation): array
    {
        $stockList = [];
        foreach ($stocks as $modelId => $stock) {
            $stockList[] = ['model_id' => (int) $modelId, 'seller_stock' => [['stock' => max(0, (int) $stock)]]];
        }
        $result = $this->shopeeService->call($company, 'POST', self::BASE . 'update_stock', [
            'json' => ['item_id' => $itemId, 'stock_list' => $stockList],
        ]);
        $response = $this->writeResult($result, $itemId);
        $this->audit->record($company, $operation, ['item_id' => $itemId, 'stocks' => $stocks], $response);

        return $response;
    }

    public function updatePrice(People $company, int $itemId, int $modelId, float $price): array
    {
        if ($itemId <= 0 || $modelId < 0) {
            return ['success' => false, 'error' => 'invalid_item_id'];
        }
        if ($price <= 0) {
            return ['success' => false, 'error' => 'invalid_price'];
        }
        $price = round($price, 2);
        $result = $this->shopeeService->call($company, 'POST', self::BASE . 'update_price', [
            'json' => ['item_id' => $itemId, 'price_list' => [['model_id' => $modelId, 'original_price' => $price]]],
        ]);
        $response = $this->writeResult($result, $itemId);
        $this->audit->record($company, 'update_price', ['item_id' => $itemId, 'model_id' => $modelId, 'price' => $price], $response);

        return $response;
    }

    /** Updates the basic text fields of an existing listing (name, SKU, description). */
    public function updateItem(People $company, int $itemId, array $fields): array
    {
        if ($itemId <= 0) {
            return ['success' => false, 'error' => 'invalid_item_id'];
        }
        $body = ['item_id' => $itemId];
        foreach (['item_name', 'item_sku', 'description'] as $field) {
            if (isset($fields[$field]) && is_string($fields[$field]) && trim($fields[$field]) !== '') {
                $body[$field] = trim($fields[$field]);
            }
        }
        if (count($body) === 1) {
            return ['success' => false, 'error' => 'nothing_to_update'];
        }
        $result = $this->shopeeService->call($company, 'POST', self::BASE . 'update_item', ['json' => $body]);
        $response = empty($result['success'])
            ? $this->failure($result)
            : ['success' => true, 'item_id' => $itemId, 'updated_fields' => array_keys(array_diff_key($body, ['item_id' => true]))];
        $this->audit->record($company, 'update_item', ['item_id' => $itemId, 'fields' => array_keys($body)], $response);

        return $response;
    }

    /**
     * Index of the shop catalog by SKU, used by stock sync. Variations are indexed by model_sku,
     * items without variations by item_sku.
     *
     * @return array{success: bool, index?: array<string, list<array{item_id:int, model_id:int, stock:?int}>>, scanned?: int, error?: string}
     */
    public function skuIndex(People $company, int $maxItems): array
    {
        $index = [];
        $offset = 0;
        $scanned = 0;
        do {
            $page = $this->shopeeService->call($company, 'GET', self::BASE . 'get_item_list', ['query' => [
                'offset' => $offset, 'page_size' => self::MAX_PAGE_SIZE, 'item_status' => ['NORMAL', 'UNLIST'],
            ]]);
            if (empty($page['success'])) {
                return $this->failure($page);
            }
            $response = $this->responseOf($page);
            $ids = array_map(static fn (array $row): int => (int) ($row['item_id'] ?? 0), $this->rows($response, 'item'));
            $items = $this->baseInfo($company, $ids);
            if ($items === null) {
                return ['success' => false, 'error' => 'item_base_info_failed'];
            }
            foreach ($items as $item) {
                $scanned++;
                $itemId = (int) ($item['item_id'] ?? 0);
                if (empty($item['has_model'])) {
                    $this->addToIndex($index, (string) ($item['item_sku'] ?? ''), $itemId, 0, $this->availableStock($item));
                    continue;
                }
                $models = $this->models($company, $itemId);
                if ($models === null) {
                    return ['success' => false, 'error' => 'model_list_failed'];
                }
                foreach ($models as $model) {
                    $this->addToIndex($index, (string) ($model['model_sku'] ?? ''), $itemId, (int) $model['model_id'], $model['stock']);
                }
            }
            $offset = (int) ($response['next_offset'] ?? 0);
        } while (!empty($response['has_next_page']) && $scanned < $maxItems && $offset > 0);

        return ['success' => true, 'index' => $index, 'scanned' => $scanned];
    }

    /** @return list<array<string, mixed>>|null */
    private function baseInfo(People $company, array $itemIds): ?array
    {
        $items = [];
        foreach (array_chunk(array_values(array_filter($itemIds)), self::BASE_INFO_BATCH) as $chunk) {
            $result = $this->shopeeService->call($company, 'GET', self::BASE . 'get_item_base_info', ['query' => [
                'item_id_list' => implode(',', $chunk),
            ]]);
            if (empty($result['success'])) {
                return null;
            }
            array_push($items, ...$this->rows($this->responseOf($result), 'item_list'));
        }

        return $items;
    }

    /** @return list<array<string, mixed>>|null */
    private function models(People $company, int $itemId): ?array
    {
        $result = $this->shopeeService->call($company, 'GET', self::BASE . 'get_model_list', ['query' => ['item_id' => $itemId]]);
        if (empty($result['success'])) {
            return null;
        }
        $response = $this->responseOf($result);
        $tiers = $this->rows($response, 'tier_variation');

        return array_map(fn (array $model): array => [
            'model_id' => (int) ($model['model_id'] ?? 0),
            'model_sku' => $model['model_sku'] ?? null,
            'name' => $this->modelName($tiers, is_array($model['tier_index'] ?? null) ? $model['tier_index'] : []),
            'price' => $model['price_info'][0]['original_price'] ?? null,
            'current_price' => $model['price_info'][0]['current_price'] ?? null,
            'stock' => $this->availableStock($model),
        ], $this->rows($response, 'model'));
    }

    private function modelName(array $tiers, array $tierIndex): string
    {
        $parts = [];
        foreach ($tierIndex as $tier => $option) {
            $parts[] = (string) ($tiers[$tier]['option_list'][$option]['option'] ?? '');
        }

        return implode(' / ', array_filter($parts));
    }

    private function summarizeItem(array $item): array
    {
        return [
            'item_id' => (int) ($item['item_id'] ?? 0),
            'item_name' => $item['item_name'] ?? null,
            'item_sku' => $item['item_sku'] ?? null,
            'item_status' => $item['item_status'] ?? null,
            'has_model' => (bool) ($item['has_model'] ?? false),
            'price' => $item['price_info'][0]['original_price'] ?? null,
            'current_price' => $item['price_info'][0]['current_price'] ?? null,
            'currency' => $item['price_info'][0]['currency'] ?? null,
            'stock' => $this->availableStock($item),
        ];
    }

    private function availableStock(array $row): ?int
    {
        $stock = $row['stock_info_v2']['summary_info']['total_available_stock'] ?? null;

        return is_numeric($stock) ? (int) $stock : null;
    }

    private function addToIndex(array &$index, string $sku, int $itemId, int $modelId, ?int $stock): void
    {
        $sku = trim($sku);
        if ($sku !== '' && $itemId > 0) {
            $index[$sku][] = ['item_id' => $itemId, 'model_id' => $modelId, 'stock' => $stock];
        }
    }

    /** Partial failures are reported per model; the write only counts as successful when none failed. */
    private function writeResult(array $result, int $itemId): array
    {
        if (empty($result['success'])) {
            return $this->failure($result);
        }
        $response = $this->responseOf($result);
        $failures = array_map(static fn (array $row): array => [
            'model_id' => $row['model_id'] ?? null,
            'reason' => $row['failed_reason'] ?? null,
        ], $this->rows($response, 'failure_list'));

        return [
            'success' => $failures === [],
            'item_id' => $itemId,
            'updated' => $this->rows($response, 'success_list'),
            'failures' => $failures,
        ] + ($failures === [] ? [] : ['error' => 'partial_failure']);
    }

    private function responseOf(array $result): array
    {
        return is_array($result['data']['response'] ?? null) ? $result['data']['response'] : [];
    }

    private function rows(array $data, string $key): array
    {
        return array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], 'is_array'));
    }

    private function failure(array $result): array
    {
        return ['success' => false, 'error' => $result['error'] ?? 'request_failed', 'message' => $result['message'] ?? null];
    }
}
