<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ExtraDataService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Publishes on Shopee the active products of the company that are already listed on Mercado Livre
 * (api-platform-integration#352). Title, description, photos, weight/size and attributes come from the ML listing;
 * price and stock come from the ERP (the stock is the source warehouse only, never Full).
 *
 * Dry run builds and validates everything and writes nothing. A real run needs the shop connected, uploads the
 * photos, creates the item and links it to the ERP product (extra data Shopee/Product item_id), one product at a time.
 */
class ShopeePublisher
{
    public const LINK_FIELD = 'item_id';
    private const ML_CONTEXT = 'MercadoLivre';
    private const MAX_SHOP_ITEMS = 5000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivre,
        private readonly ShopeeCatalogOperations $catalog,
        private readonly ShopeeStockPolicy $stockPolicy,
        private readonly ShopeeConnectionStore $store,
        private readonly ExtraDataService $extraData,
        private readonly ShopeeProductOperations $products,
    ) {
    }

    /**
     * @param array{limit?: int, skus?: list<string>, markup?: float, category_id?: int, allow_below_cost?: bool} $options
     * @return array{success: bool, dry_run: bool, error?: string, connected: bool, source_inventory?: int, candidates: int, rows: list<array<string, mixed>>}
     */
    public function run(People $company, bool $dryRun, array $options = []): array
    {
        $inventory = $this->stockPolicy->sourceInventoryId($company);
        if ($inventory === null) {
            return ['success' => false, 'dry_run' => $dryRun, 'error' => 'no_source_inventory', 'connected' => false, 'candidates' => 0, 'rows' => []];
        }
        $connected = $this->store->isConnected($company);
        if (!$dryRun && !$connected) {
            return ['success' => false, 'dry_run' => false, 'error' => 'not_connected', 'connected' => false, 'source_inventory' => $inventory, 'candidates' => 0, 'rows' => []];
        }
        $candidates = $this->candidates($company, $inventory, $options['skus'] ?? []);
        $limit = max(1, (int) ($options['limit'] ?? 1));
        $rows = [];
        $cache = ['attributes' => [], 'brands' => []];
        $channels = null;
        $done = 0;
        // Items already in the shop (including unpublished ones) must never be created twice: index them by SKU first.
        $shopIndex = null;
        if ($connected && $candidates !== []) {
            $scan = $this->products->skuIndex($company, self::MAX_SHOP_ITEMS);
            if (empty($scan['success'])) {
                return ['success' => false, 'dry_run' => $dryRun, 'error' => 'shop_index_failed:' . ($scan['error'] ?? 'unknown'), 'connected' => true, 'source_inventory' => $inventory, 'candidates' => count($candidates), 'rows' => []];
            }
            $shopIndex = $scan['index'] ?? [];
        }
        foreach ($candidates as $candidate) {
            $row = ['product_id' => (int) $candidate['id'], 'sku' => $candidate['sku'], 'ml_item' => $candidate['ml_id'], 'stock' => (int) $candidate['available']];
            $existing = $shopIndex[trim((string) $candidate['sku'])][0]['item_id'] ?? null;
            if ($existing !== null) {
                // Linking creates nothing on Shopee, so it does not consume the publish limit.
                $rows[] = $this->linkExisting($candidate, $row, (int) $existing, $dryRun);
                continue;
            }
            if ($done >= $limit) {
                continue;
            }
            $done++;
            try {
                if ($connected && $channels === null) {
                    $channels = $this->catalog->logisticsChannels($company);
                }
                $rows[] = $this->one($company, $candidate, $row, $dryRun, $connected, $options, $cache, $channels['channels'] ?? [], $channels['error'] ?? null);
            } catch (\Throwable $exception) {
                $rows[] = $row + ['status' => 'error', 'blocked' => ['exception:' . $exception::class]];
            }
        }

        return ['success' => true, 'dry_run' => $dryRun, 'connected' => $connected, 'source_inventory' => $inventory, 'candidates' => count($candidates), 'rows' => $rows];
    }

    private function linkExisting(array $candidate, array $row, int $itemId, bool $dryRun): array
    {
        if (!$dryRun) {
            $this->extraData->upsertExtraDataValue(ShopeeConnectionStore::APP_CONTEXT, 'Product', (int) $candidate['id'], self::LINK_FIELD, (string) $itemId, 'text', 'shopee');
        }

        return $row + ['status' => $dryRun ? 'would_link_existing' : 'linked_existing', 'blocked' => [], 'item_id' => $itemId];
    }

    private function one(People $company, array $candidate, array $row, bool $dryRun, bool $connected, array $options, array &$cache, array $channels, ?string $channelError): array
    {
        $item = $this->mercadoLivre->getItem((string) $candidate['ml_id'], $company);
        if (!is_array($item)) {
            return $row + ['status' => 'blocked', 'blocked' => ['ml_item_unreadable']];
        }
        $blocked = [];
        if (($item['status'] ?? '') !== 'active') {
            $blocked[] = 'ml_item_not_active';
        }
        if (!empty($item['variations'])) {
            $blocked[] = 'variations_not_supported_yet';
        }
        $attributes = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        $physical = ShopeeListingRules::physical($attributes);
        if ($physical === null) {
            $blocked[] = 'missing_weight_or_dimensions';
        }
        $pictures = array_values(array_filter(array_map(
            static fn ($picture): string => is_array($picture) ? (string) ($picture['secure_url'] ?? $picture['url'] ?? '') : '',
            is_array($item['pictures'] ?? null) ? $item['pictures'] : []
        )));
        if ($pictures === []) {
            $blocked[] = 'no_pictures';
        }
        $price = round((float) $candidate["price"] * (1 + max(0.0, (float) ($options["markup"] ?? 0)) / 100), 2);
        if ($price <= 0) {
            $blocked[] = 'invalid_price';
        }
        $net = ShopeeFees::net($price);
        $cost = (float) ($candidate['cost_price'] ?? 0);
        if ($cost > 0 && $net < $cost && empty($options['allow_below_cost'])) {
            $blocked[] = 'net_below_cost';
        }
        $description = (string) ($this->mercadoLivre->getItemDescription((string) $candidate['ml_id'], $company)['plain_text'] ?? '');
        $row += ['title' => ShopeeListingRules::title((string) ($item['title'] ?? $candidate['product'])), 'price' => $price, 'shopee_net' => $net, 'pictures' => count($pictures)];

        $shopee = ['category_id' => 0, 'attributes' => [], 'brands' => [], 'brand_mandatory' => false, 'channels' => $channels];
        if (!$connected) {
            $row['warnings'] = ['shop_not_connected: category, attributes, brand and logistics are not checked'];
            return $row + ['status' => $blocked === [] ? 'ready_local_checks' : 'blocked', 'blocked' => $blocked];
        }
        if ($channelError !== null) {
            $blocked[] = 'logistics_channels_failed:' . $channelError;
        }
        $categoryId = (int) ($options['category_id'] ?? 0);
        if ($categoryId <= 0) {
            $recommended = $this->catalog->recommendCategory($company, $row['title']);
            $categoryId = (int) ($recommended['category_id'] ?? 0);
            if ($categoryId <= 0) {
                $blocked[] = 'category:' . ($recommended['error'] ?? 'unknown');
            }
        }
        if ($categoryId > 0) {
            $cache['attributes'][$categoryId] ??= $this->catalog->attributes($company, $categoryId);
            $cache['brands'][$categoryId] ??= $this->catalog->brands($company, $categoryId);
            foreach (['attributes', 'brands'] as $kind) {
                if (empty($cache[$kind][$categoryId]['success'])) {
                    $blocked[] = $kind . '_failed:' . ($cache[$kind][$categoryId]['error'] ?? 'unknown');
                }
            }
            $shopee = [
                'category_id' => $categoryId,
                'attributes' => $cache['attributes'][$categoryId]['attributes'] ?? [],
                'brands' => $cache['brands'][$categoryId]['brands'] ?? [],
                'brand_mandatory' => !empty($cache['brands'][$categoryId]['mandatory']),
                'channels' => $channels,
            ];
        }
        $row['category_id'] = $categoryId ?: null;
        $source = [
            'sku' => (string) $candidate['sku'],
            'title' => (string) ($item['title'] ?? $candidate['product']),
            'description' => $description,
            'price' => $price,
            'stock' => (int) $candidate['available'],
            'ml_attributes' => $attributes,
        ];
        $built = ShopeeListingRules::addItem($source, $shopee, $physical ?? ['weight' => 0.01, 'length' => 1, 'width' => 1, 'height' => 1], []);
        $blocked = array_values(array_unique(array_merge($blocked, $built['blocked'])));
        $row['warnings'] = $built['warnings'];
        $row['attributes_sent'] = count($built['payload']['attribute_list']);
        if ($blocked !== []) {
            return $row + ['status' => 'blocked', 'blocked' => $blocked];
        }
        if ($dryRun) {
            return $row + ['status' => 'ready', 'blocked' => [], 'payload_preview' => array_diff_key($built['payload'], ['description' => 1, 'image' => 1])];
        }

        $imageIds = [];
        foreach (array_slice($pictures, 0, ShopeeListingRules::MAX_IMAGES) as $index => $url) {
            $file = $this->imageFile($url);
            if ($file === null) {
                continue;
            }
            $uploaded = $this->catalog->uploadImage($company, $file['content'], 'p' . $candidate['id'] . '-' . $index . '.' . $file['extension']);
            if (!empty($uploaded['success'])) {
                $imageIds[] = (string) $uploaded['image_id'];
            }
        }
        if ($imageIds === []) {
            return $row + ['status' => 'blocked', 'blocked' => ['image_upload_failed']];
        }
        $built = ShopeeListingRules::addItem($source, $shopee, $physical, $imageIds);
        $created = $this->catalog->addItem($company, $built['payload']);
        if (empty($created['success'])) {
            return $row + ['status' => 'failed', 'blocked' => [], 'error' => $created['error'] ?? 'add_item_failed', 'message' => $created['message'] ?? null];
        }
        $this->extraData->upsertExtraDataValue(ShopeeConnectionStore::APP_CONTEXT, 'Product', (int) $candidate['id'], self::LINK_FIELD, (string) $created['item_id'], 'text', 'shopee');

        return $row + ['status' => 'published', 'blocked' => [], 'item_id' => (int) $created['item_id']];
    }

    /**
     * ERP products to publish: active, with a Mercado Livre listing (not a merged duplicate), not linked to Shopee yet,
     * with stock in the source warehouse.
     *
     * @param list<string> $skus
     * @return list<array<string, mixed>>
     */
    public function candidates(People $company, int $inventoryId, array $skus = []): array
    {
        $skus = array_values(array_filter(array_map('trim', $skus)));
        $sql = "SELECT p.id, p.product, p.sku, p.price, p.cost_price, e.data_value AS ml_id, pi.available
            FROM product p
            JOIN extra_data e ON e.entity_id = p.id AND e.entity_name = 'Product'
            JOIN extra_fields f ON f.id = e.extra_fields_id AND f.context = ? AND f.field_name = 'id'
            JOIN product_inventory pi ON pi.product_id = p.id AND pi.inventory_id = ? AND pi.available > 0
            WHERE p.company_id = ? AND p.active = 1 AND p.sku <> ''
              AND NOT EXISTS (SELECT 1 FROM extra_data e2 JOIN extra_fields f2 ON f2.id = e2.extra_fields_id
                  WHERE e2.entity_name = 'Product' AND e2.entity_id = p.id
                  AND ((f2.context = ? AND f2.field_name = 'merged_into') OR (f2.context = ? AND f2.field_name = ?)))"
            . ($skus !== [] ? ' AND p.sku IN (' . implode(',', array_fill(0, count($skus), '?')) . ')' : '')
            . ' ORDER BY pi.available DESC, p.id';
        $params = [self::ML_CONTEXT, $inventoryId, (int) $company->getId(), self::ML_CONTEXT, ShopeeConnectionStore::APP_CONTEXT, self::LINK_FIELD, ...$skus];

        return $this->entityManager->getConnection()->fetchAllAssociative($sql, $params);
    }

    /** @return array{content: string, extension: string}|null JPEG or PNG bytes (WEBP is converted) */
    private function imageFile(string $url): ?array
    {
        $file = $this->mercadoLivre->downloadPublicFile($url);
        if ($file === null || strlen($file['content']) < 200) {
            return null;
        }
        $type = (string) $file['content_type'];
        if (str_contains($type, 'png')) {
            return ['content' => $file['content'], 'extension' => 'png'];
        }
        if (str_contains($type, 'jpeg') || str_contains($type, 'jpg')) {
            return ['content' => $file['content'], 'extension' => 'jpg'];
        }
        if (function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring($file['content']);
            if ($image !== false) {
                ob_start();
                imagejpeg($image, null, 92);
                $jpeg = (string) ob_get_clean();

                return $jpeg !== '' ? ['content' => $jpeg, 'extension' => 'jpg'] : null;
            }
        }

        return null;
    }
}
