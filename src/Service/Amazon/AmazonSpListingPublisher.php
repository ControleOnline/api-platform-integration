<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductFile;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\Picking\ProductBarcodeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Publishes the active ERP products on Amazon through the Listings Items API (api-platform-integration#613).
 *
 * Dry-run (default) builds every payload from ERP data and reports, per product, whether it is ready or what is
 * missing; when the seller is connected it also resolves ASIN/product type by GTIN in the Amazon catalog and the
 * required attributes of the product type. Real publication is limited to ONE pilot product, validated first with
 * mode=VALIDATION_PREVIEW; nothing is written when Amazon reports an ERROR issue.
 */
class AmazonSpListingPublisher
{
    private const LISTINGS = '/listings/2021-08-01/items/';
    public const CONFIG_DEFAULT_PRODUCT_TYPE = 'amazon-default-product-type';
    public const CONFIG_DEFAULT_BRAND = 'amazon-default-brand';
    /** Per-product overrides, extra data Amazon/Product (api-platform-integration#613). */
    public const FIELD_PRODUCT_TYPE = 'product_type';
    public const FIELD_BRAND = 'brand';
    private const ML_CONTEXT = 'MercadoLivre';

    /** @var array<string, list<string>|null> */
    private array $requiredCache = [];
    /** @var array<int, array{id: int, name: string, parent_id: int, remote_id: string}|null> */
    private array $categoryCache = [];
    /** @var array{map: array<string, mixed>, type: string, brand: string}|null */
    private ?array $companyAttributes = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmazonSpService $amazonSpService,
        private readonly AmazonSpStockSource $stockSource,
        private readonly ProductBarcodeService $barcodes,
        private readonly ConfigService $configService,
        private readonly AmazonSpWriteAudit $audit,
    ) {
    }

    /**
     * @param list<string> $skus optional subset
     * @param string $publicBaseUrl https://<tenant domain>, base of the public image URLs
     * @return array<string, mixed>
     */
    public function run(People $company, array $skus, int $limit, bool $apply, string $publicBaseUrl): array
    {
        $online = $this->amazonSpService->store()->isConnected($company);
        if ($apply && !$online) {
            return ['success' => false, 'error' => 'not_connected', 'dry_run' => false];
        }
        $limit = $apply ? 1 : max(1, $limit);
        $this->companyAttributes = null;
        $this->categoryCache = [];
        $marketplaceId = $this->amazonSpService->marketplaceIds($company)[0];
        $quantities = $this->stockSource->quantities($company, $skus, 5000);

        $rows = [];
        $counts = ['products' => 0, 'ready' => 0, 'blocked' => 0, 'offer' => 0, 'listing' => 0, 'published' => 0];
        $issueTotals = [];
        foreach ($this->products($company, $skus) as $product) {
            if ($counts['products'] >= $limit && !$apply) {
                break;
            }
            $sku = trim((string) $product->getSku());
            $input = $this->input($company, $product, $quantities[$sku] ?? null, $publicBaseUrl);
            if ($online) {
                $input = $this->resolveCatalog($company, $input);
            }
            $built = AmazonSpListingBuilder::build($input, $marketplaceId);
            if (!$online && $built['mode'] === AmazonSpListingBuilder::MODE_LISTING && $input['gtins'] !== []) {
                $built['issues'][] = 'catalog_lookup_pending_offline';
            }
            $counts['products']++;
            $counts[$built['ready'] ? 'ready' : 'blocked']++;
            $counts[$built['mode']]++;
            foreach ($built['issues'] as $issue) {
                $issueTotals[$issue] = ($issueTotals[$issue] ?? 0) + 1;
            }
            $row = [
                'sku' => $sku, 'mode' => $built['mode'], 'ready' => $built['ready'], 'issues' => $built['issues'], 'quantity' => $input['quantity'], 'price' => $input['price'],
                'product_type' => $input['product_type'], 'product_type_source' => $input['product_type_source'], 'brand' => $input['brand'], 'brand_source' => $input['brand_source'],
            ];
            if ($apply && $built['ready']) {
                $row['publish'] = $this->publish($company, $sku, $built['payload'], $marketplaceId);
                $counts['published'] += !empty($row['publish']['published']) ? 1 : 0;
            }
            $rows[] = $row;
            if ($apply && $built['ready']) {
                break; // pilot: one product, then stop.
            }
        }
        arsort($issueTotals);

        return [
            'success' => true,
            'dry_run' => !$apply,
            'connected' => $online,
            'stock_inventory_id' => $this->stockSource->ownInventoryId($company),
            'counts' => $counts,
            'issue_totals' => $issueTotals,
            'products' => $rows,
        ];
    }

    /** @return iterable<Product> active products with SKU, ordered by id */
    private function products(People $company, array $skus): iterable
    {
        $criteria = ['company' => $company, 'active' => true];
        $skus = array_values(array_filter(array_map(static fn ($sku): string => trim((string) $sku), $skus)));
        if ($skus !== []) {
            $criteria['sku'] = $skus;
        }
        foreach ($this->entityManager->getRepository(Product::class)->findBy($criteria, ['id' => 'ASC']) as $product) {
            if ($product instanceof Product && trim((string) $product->getSku()) !== '' && $product->getType() === 'product') {
                yield $product;
            }
        }
    }

    private function input(People $company, Product $product, ?int $quantity, string $publicBaseUrl): array
    {
        $codes = $this->barcodes->codesOf([(int) $product->getId()])[(int) $product->getId()] ?? [];
        $images = [];
        foreach ($this->entityManager->getRepository(ProductFile::class)->findBy(['product' => $product], ['id' => 'ASC']) as $link) {
            $file = $link instanceof ProductFile ? $link->getFile() : null;
            // Amazon downloads the images itself: only public files can be used.
            if ($file !== null && $file->getPublic() && str_starts_with(strtolower($file->getFileType()), 'image')) {
                $images[] = rtrim($publicBaseUrl, '/') . '/files/' . $file->getId() . '/download';
            }
        }

        $source = $this->attributeSource($product);
        $settings = $this->companyAttributes ??= [
            'map' => AmazonSpAttributeResolver::map($this->configService->getConfig($company, AmazonSpAttributeResolver::CONFIG_PRODUCT_TYPE_MAP)),
            'type' => $this->config($company, self::CONFIG_DEFAULT_PRODUCT_TYPE),
            'brand' => $this->config($company, self::CONFIG_DEFAULT_BRAND),
        ];
        $productType = AmazonSpAttributeResolver::productType($source['product_type'], $source['category_path'], $settings['map'], $settings['type']);
        $brand = AmazonSpAttributeResolver::brand($source['brand'], $source['ml_attributes'], $settings['brand']);

        return [
            'sku' => trim((string) $product->getSku()),
            'title' => mb_substr(trim((string) $product->getProduct()), 0, 200),
            'description' => trim(strip_tags((string) $product->getDescription())),
            'price' => (float) $product->getPrice(),
            'quantity' => $quantity,
            'gtins' => array_values(array_unique(array_column($codes, 'code'))),
            'images' => $images,
            'brand' => $brand['value'] ?? '',
            'brand_source' => $brand['source'] ?? null,
            'product_type' => $productType['value'] ?? null,
            'product_type_source' => $productType['source'] ?? null,
            'asin' => null,
            'required_attributes' => null,
        ];
    }

    /** Looks the GTIN up in the Amazon catalog (ASIN + product type) and loads the product type's required attributes. */
    private function resolveCatalog(People $company, array $input): array
    {
        foreach ($input['gtins'] as $code) {
            $gtin = AmazonSpListingBuilder::gtin((string) $code);
            if ($gtin === null) {
                continue;
            }
            $result = $this->amazonSpService->call($company, 'GET', '/catalog/2022-04-01/items', ['query' => [
                'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
                'identifiers' => [$gtin['value']],
                'identifiersType' => strtoupper($gtin['type'] === 'gtin' ? 'GTIN' : $gtin['type']),
                'includedData' => ['summaries', 'productTypes'],
            ]]);
            $item = $result['data']['items'][0] ?? null;
            if (!empty($result['success']) && is_array($item) && !empty($item['asin'])) {
                $input['asin'] = (string) $item['asin'];
                $catalogType = (string) ($item['productTypes'][0]['productType'] ?? '');
                if ($catalogType !== '') {
                    $input['product_type'] = $catalogType;
                    $input['product_type_source'] = 'amazon_catalog';
                }
                break;
            }
        }
        if ($input['asin'] === null && ($input['product_type'] ?? '') !== '') {
            $input['required_attributes'] = $this->requiredAttributes($company, (string) $input['product_type']);
        }

        return $input;
    }

    /** @return list<string>|null required attribute names from the product type definition (null = unknown) */
    public function requiredAttributes(People $company, string $productType): ?array
    {
        if (array_key_exists($productType, $this->requiredCache)) {
            return $this->requiredCache[$productType];
        }
        $this->requiredCache[$productType] = null;
        $definition = $this->amazonSpService->call($company, 'GET', '/definitions/2020-09-01/productTypes/' . rawurlencode($productType), ['query' => [
            'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
            'sellerId' => $this->amazonSpService->sellerId($company),
            'requirements' => 'LISTING',
            'locale' => 'pt_BR',
        ]]);
        $link = (string) ($definition['data']['schema']['link']['resource'] ?? '');
        if (empty($definition['success']) || $link === '') {
            return null;
        }
        $schema = json_decode((string) $this->amazonSpService->client()->downloadDocument($link), true);

        return $this->requiredCache[$productType] = is_array($schema['required'] ?? null) ? array_values(array_map('strval', $schema['required'])) : null;
    }

    /** VALIDATION_PREVIEW first; the real PUT only when Amazon returns no ERROR. */
    private function publish(People $company, string $sku, array $payload, string $marketplaceId): array
    {
        $path = self::LISTINGS . rawurlencode($this->amazonSpService->sellerId($company)) . '/' . rawurlencode($sku);
        $query = ['marketplaceIds' => [$marketplaceId], 'issueLocale' => 'pt_BR'];
        $preview = $this->amazonSpService->call($company, 'PUT', $path, ['query' => $query + ['mode' => 'VALIDATION_PREVIEW'], 'json' => $payload]);
        $errors = $this->errors($preview);
        if (empty($preview['success']) || $errors !== []) {
            return ['published' => false, 'stage' => 'validation', 'error' => $preview['error'] ?? null, 'issues' => $errors];
        }
        $result = $this->amazonSpService->call($company, 'PUT', $path, ['query' => $query, 'json' => $payload]);
        $response = [
            'success' => !empty($result['success']),
            'published' => !empty($result['success']) && ($result['data']['status'] ?? '') === 'ACCEPTED',
            'stage' => 'put',
            'status' => $result['data']['status'] ?? null,
            'submission_id' => $result['data']['submissionId'] ?? null,
            'issues' => $this->errors($result),
            'error' => $result['error'] ?? null,
        ];
        $this->audit->record($company, 'publish_listing', ['sku' => $sku, 'pilot' => true], $response);

        return $response;
    }

    /** @return list<array{code: mixed, message: mixed}> */
    private function errors(array $result): array
    {
        $errors = [];
        foreach ((array) ($result['data']['issues'] ?? []) as $issue) {
            if (is_array($issue) && strtoupper((string) ($issue['severity'] ?? '')) === 'ERROR') {
                $errors[] = ['code' => $issue['code'] ?? null, 'message' => $issue['message'] ?? null];
            }
        }

        return $errors;
    }

    /**
     * ERP data the productType/brand resolution reads: overrides and brand (extra data), the ML listing stored by
     * the ML import (showcase item settings: attributes, category) and the ML category path (product categories).
     *
     * @return array{product_type: string, brand: string, category_path: list<array{id: string, name: string}>, ml_attributes: list<array<string, mixed>>}
     */
    private function attributeSource(Product $product): array
    {
        $db = $this->entityManager->getConnection();
        $productId = (int) $product->getId();
        $out = ['product_type' => '', 'brand' => '', 'category_path' => [], 'ml_attributes' => []];
        $mlCategoryId = '';
        $brands = [];
        $rows = $db->fetchAllAssociative(
            "SELECT ef.context, ef.field_name, de.data_value
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE de.entity_name = 'Product' AND de.entity_id = ? AND ef.field_name IN ('product_type', 'brand', 'marca', 'category_id')
              ORDER BY de.id",
            [$productId]
        );
        foreach ($rows as $row) {
            $context = (string) $row['context'];
            $field = (string) $row['field_name'];
            $value = trim((string) $row['data_value']);
            if ($value === '') {
                continue;
            }
            if ($context === AmazonSpConnectionStore::APP_CONTEXT && $field === self::FIELD_PRODUCT_TYPE) {
                $out['product_type'] = $value;
            } elseif ($context === self::ML_CONTEXT && $field === 'category_id') {
                $mlCategoryId = $value;
            } elseif (in_array($field, ['brand', 'marca'], true)) {
                // The Amazon override wins over a brand kept by another module.
                $brands[$context === AmazonSpConnectionStore::APP_CONTEXT ? 0 : 1] ??= $value;
            }
        }
        ksort($brands);
        $out['brand'] = (string) (reset($brands) ?: '');

        $mlCategoryName = '';
        foreach ($db->fetchFirstColumn('SELECT settings FROM product_showcase_item WHERE product_id = ? ORDER BY id', [$productId]) as $json) {
            $settings = json_decode((string) $json, true);
            if (!is_array($settings) || ($settings['source'] ?? '') !== 'mercadolivre') {
                continue;
            }
            $out['ml_attributes'] = is_array($settings['attributes'] ?? null) ? array_values($settings['attributes']) : [];
            $mlCategoryId = $mlCategoryId !== '' ? $mlCategoryId : trim((string) ($settings['category_id'] ?? ''));
            $mlCategoryName = trim((string) ($settings['category_name'] ?? ''));
            break;
        }

        $best = [];
        $linked = $db->fetchFirstColumn(
            "SELECT c.id FROM product_category pc JOIN category c ON c.id = pc.category_id WHERE pc.product_id = ? AND c.context = 'products' ORDER BY pc.id",
            [$productId]
        );
        foreach ($linked as $categoryId) {
            $path = $this->categoryPath((int) $categoryId);
            $leaf = end($path);
            if ($leaf !== false && $mlCategoryId !== '' && $leaf['id'] === $mlCategoryId) {
                $best = $path;
                break;
            }
            if (count($path) > count($best)) {
                $best = $path;
            }
        }
        if ($best === [] && $mlCategoryId !== '') {
            $best = [['id' => $mlCategoryId, 'name' => $mlCategoryName]];
        }
        $out['category_path'] = $best;

        return $out;
    }

    /** @return list<array{id: string, name: string}> category and its parents, root first (id = ML category id when known) */
    private function categoryPath(int $categoryId): array
    {
        $path = [];
        $seen = [];
        while ($categoryId > 0 && !isset($seen[$categoryId]) && count($path) < 10) {
            $seen[$categoryId] = true;
            if (!array_key_exists($categoryId, $this->categoryCache)) {
                $row = $this->entityManager->getConnection()->fetchAssociative(
                    "SELECT c.id, c.name, c.parent_id,
                            (SELECT de.data_value FROM extra_data de JOIN extra_fields ef ON ef.id = de.extra_fields_id
                              WHERE ef.context = ? AND ef.field_name = 'id' AND de.entity_name = 'Category' AND de.entity_id = c.id
                              ORDER BY de.id DESC LIMIT 1) AS remote_id
                       FROM category c WHERE c.id = ?",
                    [self::ML_CONTEXT, $categoryId]
                );
                $this->categoryCache[$categoryId] = $row === false ? null : [
                    'id' => (int) $row['id'], 'name' => (string) $row['name'], 'parent_id' => (int) ($row['parent_id'] ?? 0), 'remote_id' => trim((string) ($row['remote_id'] ?? '')),
                ];
            }
            $category = $this->categoryCache[$categoryId];
            if ($category === null) {
                break;
            }
            // The generic "Mercado Livre" bucket is not a real category.
            if ($category['name'] !== 'Mercado Livre' || $category['remote_id'] !== '') {
                array_unshift($path, ['id' => $category['remote_id'], 'name' => $category['name']]);
            }
            $categoryId = $category['parent_id'];
        }

        return $path;
    }

    private function config(People $company, string $key): string
    {
        return trim(trim((string) ($this->configService->getConfig($company, $key) ?? '')), '"');
    }
}
