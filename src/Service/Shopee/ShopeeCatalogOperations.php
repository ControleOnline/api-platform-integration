<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\ShopeeService;

/**
 * Category, attribute, brand, logistics and image calls needed to create listings (api-platform-integration#352).
 * Reads are free; add_item and image upload are writes and are audited.
 *
 * @see https://open.shopee.com/documents/v2/v2.product.add_item
 */
class ShopeeCatalogOperations
{
    private const BASE = '/api/v2/product/';

    public function __construct(
        private readonly ShopeeService $shopeeService,
        private readonly ShopeeWriteAudit $audit,
    ) {
    }

    /** @return array{success: bool, category_id?: int, error?: string} first category Shopee recommends for the title */
    public function recommendCategory(People $company, string $title): array
    {
        $result = $this->shopeeService->call($company, 'GET', self::BASE . 'category_recommend', ['query' => ['item_name' => $title]]);
        if (empty($result['success'])) {
            return $this->failure($result);
        }
        $ids = $result['data']['response']['category_id'] ?? [];
        $first = is_array($ids) && $ids !== [] ? (int) reset($ids) : 0;

        return $first > 0 ? ['success' => true, 'category_id' => $first] : ['success' => false, 'error' => 'no_category_recommended'];
    }

    /** @return array{success: bool, attributes?: list<array<string, mixed>>, error?: string} */
    public function attributes(People $company, int $categoryId): array
    {
        $result = $this->shopeeService->call($company, 'GET', self::BASE . 'get_attributes', ['query' => ['category_id' => $categoryId, 'language' => 'pt-BR']]);
        if (empty($result['success'])) {
            return $this->failure($result);
        }

        return ['success' => true, 'attributes' => $this->rows($result['data']['response'] ?? [], 'attribute_list')];
    }

    /** @return array{success: bool, brands?: list<array<string, mixed>>, mandatory?: bool, error?: string} first 100 brands of the category */
    public function brands(People $company, int $categoryId): array
    {
        $result = $this->shopeeService->call($company, 'GET', self::BASE . 'get_brand_list', ['query' => [
            'category_id' => $categoryId, 'status' => 1, 'offset' => 0, 'page_size' => 100, 'language' => 'pt-BR',
        ]]);
        if (empty($result['success'])) {
            return $this->failure($result);
        }
        $response = is_array($result['data']['response'] ?? null) ? $result['data']['response'] : [];

        return ['success' => true, 'brands' => $this->rows($response, 'brand_list'), 'mandatory' => !empty($response['is_mandatory'])];
    }

    /** @return array{success: bool, channels?: list<array<string, mixed>>, error?: string} */
    public function logisticsChannels(People $company): array
    {
        $result = $this->shopeeService->call($company, 'GET', '/api/v2/logistics/get_channel_list');
        if (empty($result['success'])) {
            return $this->failure($result);
        }

        return ['success' => true, 'channels' => $this->rows($result['data']['response'] ?? [], 'logistics_channel_list')];
    }

    /** @return array{success: bool, image_id?: string, error?: string} */
    public function uploadImage(People $company, string $content, string $filename): array
    {
        $result = $this->shopeeService->uploadImage($company, $content, $filename);
        $this->audit->record($company, 'upload_image', ['filename' => $filename, 'bytes' => strlen($content)], $result);

        return $result;
    }

    /** @return array{success: bool, item_id?: int, error?: string, message?: ?string} */
    public function addItem(People $company, array $payload): array
    {
        $result = $this->shopeeService->call($company, 'POST', self::BASE . 'add_item', ['json' => $payload]);
        $itemId = (int) ($result['data']['response']['item_id'] ?? 0);
        $response = !empty($result['success']) && $itemId > 0 ? ['success' => true, 'item_id' => $itemId] : $this->failure($result);
        $this->audit->record($company, 'add_item', ['sku' => $payload['item_sku'] ?? null, 'category_id' => $payload['category_id'] ?? null], $response);

        return $response;
    }

    private function rows(mixed $data, string $key): array
    {
        $rows = is_array($data) && is_array($data[$key] ?? null) ? $data[$key] : [];

        return array_values(array_filter($rows, 'is_array'));
    }

    private function failure(array $result): array
    {
        return ['success' => false, 'error' => $result['error'] ?? 'request_failed', 'message' => $result['message'] ?? null];
    }
}
