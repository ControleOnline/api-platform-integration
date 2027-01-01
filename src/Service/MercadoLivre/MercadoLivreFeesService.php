<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mercado Livre fees and selling costs of a company (api-platform-integration#251).
 *
 * The queued job ml_fees_sync (run daily by the routine mercadolivre_fees_sync, or by "Atualizar agora" on the
 * integration screen) reads, from the official APIs, for every listing linked to a product:
 *  - GET /sites/{site}/listing_prices (category, price, listing type, logistic type): commission % and fixed fee;
 *  - GET /users/{seller}/shipping_options/free?item_id: what the seller pays for free shipping (agency, Full...);
 * plus a fixed fee table by price band and logistic type (listing_prices probed at fixed price points), the Full
 * billing booked by mercadolivre_finance_sync and the effective rate observed in the imported sales. The result
 * goes to the company configs documented in MercadoLivreFees.
 */
class MercadoLivreFeesService
{
    public const ROUTINE_STATE_KEY = 'MercadoLivreFees';
    private const CONTEXT = 'MercadoLivre';
    private const MULTIGET_SIZE = 20;
    private const OBSERVED_DAYS = 90;
    private const CONFIG_SELLER = 'mercado-livre-user-id';
    private const CONFIG_TAX_PCT = 'auto-manage-price-tax-pct';
    /** config.config_value is a TEXT column (64 KB). */
    private const MAX_CONFIG_BYTES = 60000;

    private const FEE_CATEGORIES = ['Tarifa de venda Mercado Livre', 'Tarifa Mercado Pago', 'Taxa de parcelamento'];
    private const SHIPPING_CATEGORIES = ['Frete Mercado Envios'];
    private const TAX_CATEGORIES = ['Impostos retidos'];
    private const FULL_CATEGORIES = ['Armazenagem e coleta Full'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ConfigService $configService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MarketplaceJobService $jobService,
    ) {}

    public function runAsProviderAdmin(People $company, callable $fn): mixed
    {
        return $this->mercadoLivreService->runAsProviderAdmin($company, $fn);
    }

    /** @return list<People> */
    public function listConnectedProviders(): array
    {
        return $this->mercadoLivreService->listConnectedProviders();
    }

    /** Downloads the fees and stores the snapshot. $deadline: unix time to stop the optional probes. */
    public function sync(People $company, ?int $deadline = null): array
    {
        $deadline ??= time() + 240;
        $sellerId = trim($this->readConfig($company, self::CONFIG_SELLER), "\" \n");
        if ($sellerId === '') {
            return ['success' => false, 'error' => 'mercadolivre_not_connected'];
        }
        $previous = $this->getFees($company);
        $categoryNames = is_array($previous['category_names'] ?? null) ? $previous['category_names'] : [];
        $errors = [];

        $links = $this->linkedListings($company);
        $items = [];
        $pending = array_chunk(array_values(array_unique(array_column($links, 'item_id'))), self::MULTIGET_SIZE);
        while ($pending !== [] && time() < $deadline) {
            $chunk = array_shift($pending);
            $response = $this->client->requestApi('GET', '/items?ids=' . implode(',', array_map('rawurlencode', $chunk))
                . '&attributes=id,site_id,status,price,category_id,listing_type_id,shipping,currency_id', [], $company);
            if (!is_array($response)) {
                // One bad id (deleted or from another account) fails the whole multiget: split until it is isolated.
                if (count($chunk) > 1) {
                    $half = (int) ceil(count($chunk) / 2);
                    array_unshift($pending, array_slice($chunk, 0, $half), array_slice($chunk, $half));
                } else {
                    $errors[] = 'item_request_failed:' . $chunk[0];
                }
                continue;
            }
            foreach ($response as $entry) {
                $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                if ((int) ($entry['code'] ?? 0) === 200 && $body !== null && isset($body['id'])) {
                    $items[(string) $body['id']] = $body;
                }
            }
        }

        $site = 'MLB';
        $currency = 'BRL';
        $priceCache = [];
        $itemRows = [];
        foreach ($items as $itemId => $item) {
            $site = (string) ($item['site_id'] ?? $site) ?: $site;
            $currency = (string) ($item['currency_id'] ?? $currency) ?: $currency;
            $logistics = MercadoLivreFees::itemLogistics($item);
            $price = (float) ($item['price'] ?? 0);
            $category = (string) ($item['category_id'] ?? '');
            $listingType = (string) ($item['listing_type_id'] ?? '');
            if ($price <= 0 || $category === '' || $listingType === '') {
                continue;
            }
            $fee = $this->listingPrice($company, $site, $category, $price, $listingType, $logistics['logistic_type'], $currency, $priceCache);
            if ($fee === null) {
                $errors[] = 'listing_prices_failed:' . $itemId;
            }
            $shipping = null;
            if (($logistics['free_shipping'] || $logistics['mandatory_free_shipping']) && $logistics['logistic_type'] !== 'self_service' && $logistics['mode'] === 'me2') {
                $shipping = MercadoLivreFees::shippingCost($this->client->requestApi('GET', '/users/' . rawurlencode($sellerId) . '/shipping_options/free', [
                    'query' => ['item_id' => $itemId, 'free_shipping' => 'true', 'verbose' => 'true'],
                ], $company));
                if ($shipping === null) {
                    $errors[] = 'shipping_options_failed:' . $itemId;
                }
            }
            if (!isset($categoryNames[$category])) {
                $categoryData = $this->client->getCategory($category, $company);
                $categoryNames[$category] = is_array($categoryData) ? (string) ($categoryData['name'] ?? $category) : $category;
            }
            $itemRows[$itemId] = [
                'item' => $itemId,
                'status' => (string) ($item['status'] ?? ''),
                'category_id' => $category,
                'listing_type_id' => $listingType,
                'logistic_type' => $logistics['logistic_type'],
                'flex' => $logistics['flex'],
                'free_shipping' => $logistics['free_shipping'] || $logistics['mandatory_free_shipping'],
                'price' => round($price, 2),
                'percentage_fee' => $fee['percentage_fee'] ?? null,
                'fixed_fee' => $fee['fixed_fee'] ?? null,
                'sale_fee_amount' => $fee['sale_fee_amount'] ?? null,
                'shipping_cost' => $shipping,
            ];
        }

        // Commission by category × listing type, and by listing type.
        $groups = [];
        $byType = [];
        foreach ($itemRows as $row) {
            if ($row['percentage_fee'] === null) {
                continue;
            }
            $key = $row['category_id'] . '|' . $row['listing_type_id'];
            $groups[$key]['category_id'] = $row['category_id'];
            $groups[$key]['listing_type_id'] = $row['listing_type_id'];
            $groups[$key]['pcts'][] = $row['percentage_fee'];
            $byType[$row['listing_type_id']][] = $row['percentage_fee'];
        }
        $commissions = [];
        foreach ($groups as $group) {
            $stats = MercadoLivreFees::stats($group['pcts']);
            $commissions[] = [
                'category_id' => $group['category_id'],
                'category_name' => $categoryNames[$group['category_id']] ?? $group['category_id'],
                'listing_type_id' => $group['listing_type_id'],
                'listing_type_name' => MercadoLivreFees::LISTING_TYPE_NAMES[$group['listing_type_id']] ?? $group['listing_type_id'],
                'percentage_fee' => $stats['avg'],
                'percentage_fee_min' => $stats['min'],
                'percentage_fee_max' => $stats['max'],
                'items' => $stats['count'],
            ];
        }
        usort($commissions, static fn (array $a, array $b): int => [$b['items'], $a['category_name']] <=> [$a['items'], $b['category_name']]);
        $byListingType = [];
        foreach ($byType as $type => $pcts) {
            $byListingType[$type] = ['name' => MercadoLivreFees::LISTING_TYPE_NAMES[$type] ?? $type] + MercadoLivreFees::stats($pcts);
        }

        // Seller paid shipping by logistic type.
        $shippingByLogistic = [];
        foreach ($itemRows as $row) {
            if ($row['shipping_cost'] !== null) {
                $shippingByLogistic[(string) $row['logistic_type']][] = $row['shipping_cost'];
            }
        }
        $shippingStats = [];
        foreach ($shippingByLogistic as $type => $costs) {
            $shippingStats[$type] = MercadoLivreFees::stats($costs);
        }

        // Fixed fee bands: probe the most used category (classic listing) at fixed price points per logistic type.
        $mainCategory = $commissions[0]['category_id'] ?? null;
        $fixedFees = is_array($previous['fixed_fee_bands'] ?? null) ? $previous['fixed_fee_bands'] : [];
        if ($mainCategory !== null) {
            $probed = [];
            foreach (MercadoLivreFees::FIXED_FEE_LOGISTICS as $logistic) {
                $points = [];
                foreach (MercadoLivreFees::FIXED_FEE_PRICES as $price) {
                    if (time() >= $deadline) {
                        break 2;
                    }
                    $fee = $this->listingPrice($company, $site, $mainCategory, $price, 'gold_special', $logistic, $currency, $priceCache);
                    $points[(string) $price] = $fee['fixed_fee'] ?? null;
                }
                $probed[$logistic] = MercadoLivreFees::fixedFeeBands($points);
            }
            if (count($probed) === count(MercadoLivreFees::FIXED_FEE_LOGISTICS)) {
                $fixedFees = $probed;
            } else {
                $errors[] = 'fixed_fee_probe_incomplete';
            }
        }
        // Free shipping threshold: where the Flex fixed fee stops (official rule: price >= TH has no fixed fee).
        $threshold = null;
        foreach ((array) ($fixedFees['self_service'] ?? []) as $band) {
            if ((float) $band['fixed_fee'] <= 0 && (float) $band['price_from'] > 0) {
                $threshold = (float) $band['price_from'];
            }
        }

        $flex = MercadoLivreFees::normalizeFlex($this->readConfig($company, MercadoLivreFees::CONFIG_FLEX));
        $snapshot = [
            'updated_at' => date('Y-m-d H:i:s'),
            'site_id' => $site,
            'currency_id' => $currency,
            'listings' => count($itemRows),
            'listings_linked' => count(array_unique(array_column($links, 'item_id'))),
            'commissions' => $commissions,
            'commission_by_listing_type' => $byListingType,
            'fixed_fee_category_id' => $mainCategory,
            'fixed_fee_bands' => $fixedFees,
            'free_shipping_threshold' => $threshold,
            'shipping_by_logistic' => $shippingStats,
            'full_billing' => $this->fullBilling($company),
            'observed' => $this->observed($company, $flex),
            'category_names' => $categoryNames,
            'errors' => array_slice(array_values(array_unique($errors)), 0, 20),
        ];
        $this->writeConfig($company, MercadoLivreFees::CONFIG_FEES, $this->fitConfig($snapshot, ['category_names']));

        $observedByProduct = $this->observedByProduct($company);
        $byProduct = [];
        foreach ($links as $link) {
            if (isset($itemRows[$link['item_id']])) {
                $row = MercadoLivreFees::applyObserved($itemRows[$link['item_id']], $observedByProduct[(int) $link['product_id']] ?? null);
                unset($row['status']);
                $byProduct[(string) $link['product_id']][$link['item_id']] = $row;
            }
        }
        $byProduct = array_map('array_values', $byProduct);
        $this->writeConfig($company, MercadoLivreFees::CONFIG_ITEMS, $this->fitItems($byProduct));

        return [
            'success' => true,
            'listings' => count($itemRows),
            'commissions' => count($commissions),
            'products' => count($byProduct),
            'fixed_fee_logistics' => count($fixedFees),
            'errors' => $snapshot['errors'],
        ];
    }

    public function getFees(People $company): array
    {
        $value = json_decode($this->readConfig($company, MercadoLivreFees::CONFIG_FEES), true);

        return is_array($value) ? $value : [];
    }

    /** @return array<string, list<array>> */
    public function getItems(People $company): array
    {
        $value = json_decode($this->readConfig($company, MercadoLivreFees::CONFIG_ITEMS), true);

        return is_array($value) ? $value : [];
    }

    /** Everything the "Taxas e custos" section shows. */
    public function getSettings(People $company): array
    {
        $fees = $this->getFees($company);
        unset($fees['category_names']);
        $packaging = MercadoLivreFees::normalizePackaging($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING));
        $jobs = $this->jobService->list($company, [\ControleOnline\Service\Marketplace\Jobs\MercadoLivreFeesSyncJob::TYPE], 5);

        return [
            'fees' => $fees === [] ? null : $fees,
            'flex' => MercadoLivreFees::normalizeFlex($this->readConfig($company, MercadoLivreFees::CONFIG_FLEX)),
            'packaging' => $packaging + ['total' => MercadoLivreFees::packagingTotal($packaging)],
            'jobs' => $jobs,
            'config_keys' => [
                'fees' => MercadoLivreFees::CONFIG_FEES,
                'items' => MercadoLivreFees::CONFIG_ITEMS,
                'flex' => MercadoLivreFees::CONFIG_FLEX,
                'packaging' => MercadoLivreFees::CONFIG_PACKAGING,
                'packaging_overrides' => MercadoLivreFees::CONFIG_PACKAGING_OVERRIDES,
            ],
        ];
    }

    /** Saves the own Flex cost and the default packaging (the screen sends both). */
    public function saveSettings(People $company, array $payload): array
    {
        if (array_key_exists('flex', $payload)) {
            $this->writeConfig($company, MercadoLivreFees::CONFIG_FLEX, MercadoLivreFees::normalizeFlex($payload['flex']));
        }
        if (array_key_exists('packaging', $payload)) {
            $this->writeConfig($company, MercadoLivreFees::CONFIG_PACKAGING, MercadoLivreFees::normalizePackaging($payload['packaging']));
        }

        return ['success' => true] + $this->getSettings($company);
    }

    /** Own packaging cost of a product (null = back to the company default). */
    public function saveProductPackaging(People $company, int $productId, mixed $cost): array
    {
        if (!$this->productBelongs($company, $productId)) {
            return ['success' => false, 'error' => 'product_not_found'];
        }
        $overrides = MercadoLivreFees::normalizePackagingOverrides($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING_OVERRIDES));
        $money = MercadoLivreFees::money($cost);
        if ($cost === null || $cost === '' || $money === null) {
            unset($overrides[(string) $productId]);
        } else {
            $overrides[(string) $productId] = $money;
        }
        $this->writeConfig($company, MercadoLivreFees::CONFIG_PACKAGING_OVERRIDES, $overrides);

        return ['success' => true] + $this->productCosts($company, $productId);
    }

    /**
     * Cost and margin of a product, per Mercado Livre listing (or the product price when it has none):
     * commission, fixed fee, shipping (or own Flex delivery), packaging, product cost (estimated or real), tax.
     */
    public function productCosts(People $company, int $productId): array
    {
        $product = $this->productRow($company, $productId);
        if ($product === null) {
            return ['success' => false, 'error' => 'product_not_found'];
        }
        $fees = $this->getFees($company);
        $flex = MercadoLivreFees::normalizeFlex($this->readConfig($company, MercadoLivreFees::CONFIG_FLEX));
        $packagingDefault = MercadoLivreFees::packagingTotal(MercadoLivreFees::normalizePackaging($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING)));
        $overrides = MercadoLivreFees::normalizePackagingOverrides($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING_OVERRIDES));
        $hasOverride = array_key_exists((string) $productId, $overrides);
        $packaging = $hasOverride ? $overrides[(string) $productId] : $packagingDefault;
        $taxPct = (float) (MercadoLivreFees::money(trim($this->readConfig($company, self::CONFIG_TAX_PCT), '"')) ?? 0);

        $listings = [];
        foreach ((array) ($this->getItems($company)[(string) $productId] ?? []) as $item) {
            $price = (float) ($item['price'] ?? 0);
            if ($price <= 0) {
                continue;
            }
            $cost = $this->resolveCost($product, $price);
            $isFlexOnly = ($item['logistic_type'] ?? null) === 'self_service';
            if ($isFlexOnly) {
                [$shipping, $shippingSource] = [MercadoLivreFees::flexCostFor($flex), 'flex_own'];
            } elseif (isset($item['shipping_cost'])) {
                [$shipping, $shippingSource] = [(float) $item['shipping_cost'], (string) ($item['shipping_source'] ?? 'mercadolivre')];
            } elseif (!empty($item['free_shipping'])) {
                [$shipping, $shippingSource] = [null, 'mercadolivre'];
            } else {
                [$shipping, $shippingSource] = [0.0, 'buyer'];
            }
            $listings[] = [
                'item' => $item['item'] ?? null,
                'listing_type_id' => $item['listing_type_id'] ?? null,
                'listing_type_name' => MercadoLivreFees::LISTING_TYPE_NAMES[(string) ($item['listing_type_id'] ?? '')] ?? ($item['listing_type_id'] ?? null),
                'logistic_type' => $item['logistic_type'] ?? null,
                'flex' => !empty($item['flex']),
                // Flex as a second channel of a non Flex listing: what a Flex sale would cost.
                'flex_delivery_cost' => !empty($item['flex']) ? MercadoLivreFees::flexCostFor($flex) : null,
                'category_id' => $item['category_id'] ?? null,
                'category_name' => $fees['category_names'][(string) ($item['category_id'] ?? '')] ?? null,
            ] + MercadoLivreFees::breakdown(
                $price,
                isset($item['percentage_fee']) ? (float) $item['percentage_fee'] : null,
                isset($item['fixed_fee']) ? (float) $item['fixed_fee'] : null,
                $shipping,
                $shippingSource,
                $packaging,
                $hasOverride ? 'product' : 'default',
                $cost['amount'],
                $cost['source'],
                $taxPct,
            ) + ['cost_estimated' => $cost['estimated']];
        }
        if ($listings === [] && (float) $product['price'] > 0) {
            $cost = $this->resolveCost($product, (float) $product['price']);
            $listings[] = ['item' => null, 'listing_type_id' => null, 'listing_type_name' => null, 'logistic_type' => null, 'flex' => false, 'flex_delivery_cost' => null, 'category_id' => null, 'category_name' => null]
                + MercadoLivreFees::breakdown((float) $product['price'], null, null, null, 'none', $packaging, $hasOverride ? 'product' : 'default', $cost['amount'], $cost['source'], $taxPct)
                + ['cost_estimated' => $cost['estimated']];
        }

        return [
            'success' => true,
            'product_id' => $productId,
            'product_price' => round((float) $product['price'], 2),
            'fees_updated_at' => $fees['updated_at'] ?? null,
            'packaging' => ['default' => $packagingDefault, 'override' => $hasOverride ? $overrides[(string) $productId] : null, 'applied' => $packaging],
            'flex_cost' => MercadoLivreFees::flexCostFor($flex),
            'tax_pct' => $taxPct,
            'listings' => $listings,
        ];
    }

    /**
     * Cost snapshot of one product sold, for the order finance (api-platform-integration#407): unit cost (supplier,
     * else product, else the estimated half of the price), its source, whether it is an estimate, the preferred
     * supplier and the packaging per unit (product override, else the company default).
     *
     * @return array{unit_cost: ?float, cost_source: ?string, cost_estimated: bool, supplier_id: ?int, packaging_unit: float, packaging_source: string}
     */
    public function orderItemCosts(People $company, int $productId, float $unitPrice): array
    {
        $product = $this->productRow($company, $productId);
        $cost = $product === null ? null : $this->resolveCost($product, $unitPrice);
        $supplier = null;
        try {
            $value = $this->connection()->fetchOne('SELECT people_id FROM product_people WHERE product_id = ? AND cost_price > 0 ORDER BY cost_price ASC, id ASC LIMIT 1', [$productId]);
            $supplier = $value !== null && $value !== false ? (int) $value : null;
        } catch (\Throwable) {
        }
        $overrides = MercadoLivreFees::normalizePackagingOverrides($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING_OVERRIDES));
        $hasOverride = array_key_exists((string) $productId, $overrides);
        $packaging = $hasOverride ? $overrides[(string) $productId]
            : MercadoLivreFees::packagingTotal(MercadoLivreFees::normalizePackaging($this->readConfig($company, MercadoLivreFees::CONFIG_PACKAGING)));

        return [
            'unit_cost' => $cost['amount'] ?? null,
            'cost_source' => $cost['source'] ?? null,
            'cost_estimated' => $cost['estimated'] ?? true,
            'supplier_id' => $cost !== null && ($cost['source'] ?? '') === 'supplier' ? $supplier : null,
            'packaging_unit' => round((float) $packaging, 4),
            'packaging_source' => $hasOverride ? 'product' : 'default',
        ];
    }

    /** Cost of an own Flex delivery for an order (region of the buyer zip when regions are configured). */
    public function flexDeliveryCost(People $company, ?string $zip = null): ?float
    {
        return MercadoLivreFees::flexCostFor(MercadoLivreFees::normalizeFlex($this->readConfig($company, MercadoLivreFees::CONFIG_FLEX)), $zip);
    }

    public function hasFlexRegions(People $company): bool
    {
        return MercadoLivreFees::normalizeFlex($this->readConfig($company, MercadoLivreFees::CONFIG_FLEX))['regions'] !== [];
    }

    public function getRoutineState(People $company): array
    {
        $info = json_decode((string) json_encode($company->getOtherInformations(true)), true);
        $state = is_array($info) ? ($info[self::ROUTINE_STATE_KEY] ?? []) : [];

        return is_array($state) ? $state : [];
    }

    public function storeRoutineState(People $company, array $patch): void
    {
        $company->addOtherInformations(self::ROUTINE_STATE_KEY, array_merge($this->getRoutineState($company), $patch));
        $this->entityManager->persist($company);
        $this->entityManager->flush();
    }

    public function enqueue(People $company, ?People $by = null): array
    {
        return $this->jobService->enqueue($company, \ControleOnline\Service\Marketplace\Jobs\MercadoLivreFeesSyncJob::TYPE, [], $by);
    }

    /** @return array{percentage_fee: ?float, fixed_fee: float, sale_fee_amount: ?float, listing_type_name: ?string}|null */
    private function listingPrice(People $company, string $site, string $category, float $price, string $listingType, ?string $logistic, string $currency, array &$cache): ?array
    {
        $query = array_filter([
            'price' => number_format($price, 2, '.', ''),
            'category_id' => $category,
            'listing_type_id' => $listingType,
            'currency_id' => $currency,
            'logistic_type' => $logistic,
            'shipping_mode' => $logistic !== null ? 'me2' : null,
        ], static fn ($v): bool => $v !== null && $v !== '');
        $key = http_build_query($query);
        if (!array_key_exists($key, $cache)) {
            $response = $this->client->requestApi('GET', '/sites/' . rawurlencode($site) . '/listing_prices', ['query' => $query], $company);
            $cache[$key] = MercadoLivreFees::saleFee(MercadoLivreFees::pickListingPrice($response, $listingType));
        }

        return $cache[$key];
    }

    /** @return list<array{product_id: int, item_id: string}> listings linked to products (merged duplicates count for the main product). */
    private function linkedListings(People $company): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT COALESCE(mp.id, p.id) AS product_id, de.data_value AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
               LEFT JOIN extra_data mi ON mi.entity_name = 'Product' AND mi.entity_id = p.id
                    AND mi.extra_fields_id IN (SELECT id FROM extra_fields WHERE context = :context AND field_name = :merged)
               LEFT JOIN product mp ON mp.id = mi.data_value
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product' AND p.company_id = :company
                AND de.data_value <> ''",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId(), 'merged' => MercadoLivreProductMergeService::FIELD_MERGED_INTO]
        );

        $rows = (new MercadoLivreListingStore($this->entityManager))->withAdditional($rows, (int) $company->getId());

        return array_map(static fn (array $row): array => ['product_id' => (int) $row['product_id'], 'item_id' => trim((string) $row['item_id'])], $rows);
    }

    /**
     * Effective rate of the imported sales (last 90 days, canceled excluded), by logistic type: ML/MP fees,
     * seller paid shipping and retained taxes as a share of the sales value, plus the own Flex delivery cost.
     */
    /**
     * Fees and seller shipping booked on the sales of each product in the last days, only orders with a single
     * product (the bill of a mixed order cannot be split by product). Merged duplicates count for the main product.
     *
     * @return array<int, array{orders: int, units: float, revenue: float, fees: float, shipping: float}>
     */
    private function observedByProduct(People $company): array
    {
        $since = date('Y-m-d', strtotime('-' . self::OBSERVED_DAYS . ' days'));
        try {
            $rows = $this->connection()->fetchAllAssociative(
                "SELECT single.product_id, single.order_id, single.units, single.revenue, c.name AS category, SUM(i.price) AS amount
                   FROM (
                        SELECT o.id AS order_id, MIN(COALESCE(mp.id, op.product_id)) AS product_id, SUM(op.quantity) AS units, o.price AS revenue
                          FROM orders o
                          JOIN status s ON s.id = o.status_id
                          JOIN order_product op ON op.order_id = o.id AND op.order_product_id IS NULL
                          LEFT JOIN extra_data mi ON mi.entity_name = 'Product' AND mi.entity_id = op.product_id
                               AND mi.extra_fields_id IN (SELECT id FROM extra_fields WHERE context = :context AND field_name = :merged)
                          LEFT JOIN product mp ON mp.id = mi.data_value
                         WHERE o.provider_id = :company AND o.app = 'MercadoLivre' AND o.order_type = 'sale'
                           AND s.real_status <> 'canceled' AND o.order_date >= :since
                         GROUP BY o.id, o.price
                        HAVING COUNT(DISTINCT COALESCE(mp.id, op.product_id)) = 1
                   ) single
                   JOIN order_invoice oi ON oi.order_id = single.order_id
                   JOIN invoice i ON i.id = oi.invoice_id
                   JOIN category c ON c.id = i.category_id AND c.name IN (:categories)
                  GROUP BY single.product_id, single.order_id, single.units, single.revenue, c.name",
                [
                    'company' => (int) $company->getId(),
                    'since' => $since,
                    'context' => self::CONTEXT,
                    'merged' => MercadoLivreProductMergeService::FIELD_MERGED_INTO,
                    'categories' => array_merge(self::FEE_CATEGORIES, self::SHIPPING_CATEGORIES),
                ],
                ['categories' => ArrayParameterType::STRING]
            );
        } catch (\Throwable) {
            return [];
        }

        $orders = [];
        foreach ($rows as $row) {
            $orderId = (int) $row['order_id'];
            $orders[$orderId] ??= ['product_id' => (int) $row['product_id'], 'units' => (float) $row['units'], 'revenue' => (float) $row['revenue'], 'fees' => 0.0, 'shipping' => 0.0];
            if (in_array((string) $row['category'], self::SHIPPING_CATEGORIES, true)) {
                $orders[$orderId]['shipping'] += abs((float) $row['amount']);
            } else {
                $orders[$orderId]['fees'] += abs((float) $row['amount']);
            }
        }
        $products = [];
        foreach ($orders as $order) {
            if ($order['units'] <= 0 || $order['revenue'] <= 0) {
                continue;
            }
            $id = $order['product_id'];
            $products[$id] ??= ['orders' => 0, 'units' => 0.0, 'revenue' => 0.0, 'fees' => 0.0, 'shipping' => 0.0];
            $products[$id]['orders']++;
            $products[$id]['units'] += $order['units'];
            $products[$id]['revenue'] += $order['revenue'];
            $products[$id]['fees'] += $order['fees'];
            $products[$id]['shipping'] += $order['shipping'];
        }

        return $products;
    }

    private function observed(People $company, array $flex): array
    {
        $since = date('Y-m-d', strtotime('-' . self::OBSERVED_DAYS . ' days'));
        $categories = array_merge(self::FEE_CATEGORIES, self::SHIPPING_CATEGORIES, self::TAX_CATEGORIES);
        try {
            $rows = $this->connection()->fetchAllAssociative(
                "SELECT o.id, o.price,
                        IF(JSON_VALID(o.other_informations), JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreShipment.logistic_type')), NULL) AS logistic_type,
                        c.name AS category, SUM(i.price) AS amount
                   FROM orders o
                   JOIN status s ON s.id = o.status_id
                   LEFT JOIN order_invoice oi ON oi.order_id = o.id
                   LEFT JOIN invoice i ON i.id = oi.invoice_id
                   LEFT JOIN category c ON c.id = i.category_id AND c.name IN (:categories)
                  WHERE o.provider_id = :company AND o.app = 'MercadoLivre' AND o.order_type = 'sale'
                    AND s.real_status <> 'canceled' AND o.order_date >= :since
                  GROUP BY o.id, o.price, logistic_type, c.name",
                ['company' => (int) $company->getId(), 'since' => $since, 'categories' => $categories],
                ['categories' => ArrayParameterType::STRING]
            );
        } catch (\Throwable $exception) {
            return ['error' => 'observed_query_failed'];
        }

        $orders = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $orders[$id] ??= ['price' => (float) $row['price'], 'logistic' => (string) ($row['logistic_type'] ?: 'unknown'), 'fees' => 0.0, 'shipping' => 0.0, 'tax' => 0.0, 'booked' => false];
            $category = (string) ($row['category'] ?? '');
            $amount = (float) ($row['amount'] ?? 0);
            if (in_array($category, self::FEE_CATEGORIES, true)) {
                $orders[$id]['fees'] += $amount;
                $orders[$id]['booked'] = true;
            } elseif (in_array($category, self::SHIPPING_CATEGORIES, true)) {
                $orders[$id]['shipping'] += $amount;
                $orders[$id]['booked'] = true;
            } elseif (in_array($category, self::TAX_CATEGORIES, true)) {
                $orders[$id]['tax'] += $amount;
                $orders[$id]['booked'] = true;
            }
        }

        $flexCost = MercadoLivreFees::flexCostFor($flex);
        $groups = [];
        foreach ($orders as $order) {
            if (!$order['booked'] || $order['price'] <= 0) {
                continue; // finance not imported yet: would understate the rate
            }
            $key = $order['logistic'];
            $groups[$key] ??= ['orders' => 0, 'revenue' => 0.0, 'fees' => 0.0, 'shipping' => 0.0, 'tax' => 0.0, 'own_delivery' => 0.0];
            $groups[$key]['orders']++;
            $groups[$key]['revenue'] += $order['price'];
            $groups[$key]['fees'] += $order['fees'];
            $groups[$key]['shipping'] += $order['shipping'];
            $groups[$key]['tax'] += $order['tax'];
            if ($key === 'self_service' && $flexCost !== null) {
                $groups[$key]['own_delivery'] += $flexCost;
            }
        }
        $total = ['orders' => 0, 'revenue' => 0.0, 'fees' => 0.0, 'shipping' => 0.0, 'tax' => 0.0, 'own_delivery' => 0.0];
        $byLogistic = [];
        foreach ($groups as $key => $group) {
            foreach ($total as $field => $_) {
                $total[$field] += $group[$field];
            }
            $byLogistic[$key] = self::rates($group);
        }

        return ['days' => self::OBSERVED_DAYS, 'since' => $since, 'total' => self::rates($total), 'by_logistic' => $byLogistic];
    }

    private static function rates(array $group): array
    {
        $revenue = (float) $group['revenue'];
        $pct = static fn (float $value): ?float => $revenue > 0 ? round($value / $revenue * 100, 2) : null;
        $all = $group['fees'] + $group['shipping'] + $group['tax'] + $group['own_delivery'];

        return [
            'orders' => (int) $group['orders'],
            'revenue' => round($revenue, 2),
            'fees' => round($group['fees'], 2),
            'fees_pct' => $pct($group['fees']),
            'shipping' => round($group['shipping'], 2),
            'shipping_pct' => $pct($group['shipping']),
            'tax' => round($group['tax'], 2),
            'tax_pct' => $pct($group['tax']),
            'own_delivery' => round($group['own_delivery'], 2),
            'own_delivery_pct' => $pct($group['own_delivery']),
            'total_pct' => $pct($all),
        ];
    }

    /** Full charges of the monthly billing (booked by mercadolivre_finance_sync) and the units sold by Full each month. */
    private function fullBilling(People $company): array
    {
        try {
            $charges = $this->connection()->fetchAllAssociative(
                "SELECT DATE_FORMAT(i.due_date, '%Y-%m') AS period, SUM(i.price) AS amount
                   FROM invoice i JOIN category c ON c.id = i.category_id
                  WHERE i.payer_id = :company AND c.name IN (:categories) AND i.due_date >= :since
                  GROUP BY period ORDER BY period DESC",
                ['company' => (int) $company->getId(), 'categories' => self::FULL_CATEGORIES, 'since' => date('Y-m-01', strtotime('-6 months'))],
                ['categories' => ArrayParameterType::STRING]
            );
            $units = [];
            foreach ($this->connection()->fetchAllAssociative(
                "SELECT DATE_FORMAT(o.order_date, '%Y-%m') AS period, SUM(op.quantity) AS units
                   FROM orders o JOIN status s ON s.id = o.status_id JOIN order_product op ON op.order_id = o.id AND op.order_product_id IS NULL
                  WHERE o.provider_id = :company AND o.app = 'MercadoLivre' AND o.order_type = 'sale' AND s.real_status <> 'canceled'
                    AND o.order_date >= :since AND JSON_VALID(o.other_informations)
                    AND JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreShipment.logistic_type')) = 'fulfillment'
                  GROUP BY period",
                ['company' => (int) $company->getId(), 'since' => date('Y-m-01', strtotime('-6 months'))]
            ) as $row) {
                $units[$row['period']] = (float) $row['units'];
            }
        } catch (\Throwable) {
            return ['months' => [], 'error' => 'full_billing_query_failed'];
        }

        $months = [];
        foreach ($charges as $row) {
            $amount = round((float) $row['amount'], 2);
            $sold = $units[$row['period']] ?? 0.0;
            $months[] = ['period' => $row['period'], 'amount' => $amount, 'units_sold' => $sold, 'per_unit' => $sold > 0 ? round($amount / $sold, 2) : null];
        }
        $closed = array_values(array_filter($months, static fn (array $m): bool => $m['period'] < date('Y-m')));

        return [
            'months' => $months,
            'avg_monthly' => $closed !== [] ? round(array_sum(array_column($closed, 'amount')) / count($closed), 2) : null,
            'avg_per_unit' => MercadoLivreFees::stats(array_column($closed, 'per_unit'))['avg'],
        ];
    }

    /** @return array{price: float, cost_price: ?float, cost_estimated: bool, cost_source: ?string, supplier_cost: ?float}|null */
    private function productRow(People $company, int $productId): ?array
    {
        $connection = $this->connection();
        try {
            $row = $connection->fetchAssociative(
                'SELECT price, cost_price, cost_estimated, cost_source FROM product WHERE id = ? AND company_id = ?',
                [$productId, (int) $company->getId()]
            );
        } catch (\Throwable) {
            // Schema without the estimated cost columns (api-platform-products#48).
            $row = $connection->fetchAssociative('SELECT price, NULL AS cost_price, 0 AS cost_estimated, NULL AS cost_source FROM product WHERE id = ? AND company_id = ?', [$productId, (int) $company->getId()]);
        }
        if (!is_array($row)) {
            return null;
        }
        $supplier = null;
        try {
            $value = $connection->fetchOne('SELECT MIN(cost_price) FROM product_people WHERE product_id = ? AND cost_price > 0', [$productId]);
            $supplier = $value !== null && $value !== false ? (float) $value : null;
        } catch (\Throwable) {
        }

        return [
            'price' => (float) ($row['price'] ?? 0),
            'cost_price' => isset($row['cost_price']) && (float) $row['cost_price'] > 0 ? (float) $row['cost_price'] : null,
            'cost_estimated' => (bool) ($row['cost_estimated'] ?? false),
            'cost_source' => isset($row['cost_source']) ? (string) $row['cost_source'] : null,
            'supplier_cost' => $supplier,
        ];
    }

    /**
     * Unit cost: supplier cost, else the product cost (flagged estimated or real), else 50% of the price (the
     * owner's rule while there is no real cost, api-platform-products#48).
     *
     * @return array{amount: float, source: string, estimated: bool}
     */
    private function resolveCost(array $product, float $price): array
    {
        if ($product['supplier_cost'] !== null) {
            return ['amount' => round($product['supplier_cost'], 2), 'source' => 'supplier', 'estimated' => false];
        }
        if ($product['cost_price'] !== null) {
            return ['amount' => round($product['cost_price'], 2), 'source' => $product['cost_source'] ?: ($product['cost_estimated'] ? 'estimated' : 'product'), 'estimated' => $product['cost_estimated']];
        }

        return ['amount' => round($price * 0.5, 2), 'source' => 'estimated_half_price', 'estimated' => true];
    }

    private function productBelongs(People $company, int $productId): bool
    {
        return (bool) $this->connection()->fetchOne('SELECT 1 FROM product WHERE id = ? AND company_id = ?', [$productId, (int) $company->getId()]);
    }

    /** Drops the bulky keys when the snapshot would not fit the config column. */
    private function fitConfig(array $value, array $droppable): array
    {
        foreach ($droppable as $key) {
            if (strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= self::MAX_CONFIG_BYTES) {
                break;
            }
            unset($value[$key]);
        }
        while (strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_CONFIG_BYTES && count($value['commissions'] ?? []) > 10) {
            array_pop($value['commissions']);
            $value['commissions_truncated'] = true;
        }

        return $value;
    }

    /** Keeps the per product listings under the column size: when too big, only the cheapest listing of each product. */
    private function fitItems(array $byProduct): array
    {
        $size = static fn (array $v): int => strlen((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($size($byProduct) <= self::MAX_CONFIG_BYTES) {
            return $byProduct;
        }
        foreach ($byProduct as $productId => $listings) {
            usort($listings, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);
            $byProduct[$productId] = [$listings[0]];
        }

        return $byProduct;
    }

    private function readConfig(People $company, string $key): string
    {
        $value = $this->configService->getConfig($company, $key);
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return trim((string) ($value ?? ''));
    }

    private function writeConfig(People $company, string $key, array $value): void
    {
        $config = $this->configService->discoveryConfig($company, $key);
        if ($config === null) {
            return;
        }
        if (!$config->getModule() instanceof Module) {
            $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
        }
        $config->setConfigValue((string) json_encode($value === [] ? new \stdClass() : $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $config->setVisibility('private');
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
