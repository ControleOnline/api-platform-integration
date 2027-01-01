<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sends the price range calculated by the ERP for each stock (product_inventory.minimum_price/maximum_price,
 * api-platform-products#27) to the Mercado Livre listing as its pricing automation
 * (api-platform-integration#167). Only stocks with auto_manage_price on that sell on Mercado Livre (linked to a
 * "mercadolivre" showcase, or the Full warehouse). Result and pushed range are kept in the product extra data
 * ("pricing_automation_*"), so errors are visible and unchanged ranges are not sent again.
 *
 * Single owner of the price (api-platform-integration#664): it runs only for the stocks a trigger queued
 * (MercadoLivrePricingQueueRoutine) or an operator asked for (mercadolivre:pricing:sync), never as a daily sweep, and
 * a range from an estimated cost never sets a price (the product is flagged needs_real_cost instead).
 */
class MercadoLivrePricingAutomationService
{
    private const CONTEXT = 'MercadoLivre';
    private const ACCESS_TOKEN_CONFIG = 'mercado-livre-access-token';
    /** Company switch of the price part of the auto management (api-platform-products#41); default on. */
    public const PRICE_ENABLED_CONFIG = 'auto-manage-price-enabled';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ExtraDataService $extraDataService,
        private readonly ConfigService $configService,
        // Injected so its constructor installs the token refresher on the shared client.
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    /**
     * @param list<int>|null $productInventoryIds null = every eligible stock of the company
     * @return array{pushed: int, unchanged: int, failed: int, skipped: int, results: list<array<string, mixed>>}
     */
    /** @param array<string, float>|null $snapshotPrices item id => price in the snapshot: lowers listings raised above max(minimum, snapshot) */
    /** @param list<int>|null $correctToFloor products whose stored floor is the correction reference (no snapshot file) */
    public function syncCompany(People $company, ?array $productInventoryIds = null, int $limit = 200, bool $dryRun = false, ?array $snapshotPrices = null, ?array $correctToFloor = null): array
    {
        $this->snapshotPrices = $snapshotPrices;
        $summary = ['pushed' => 0, 'unchanged' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => $dryRun, 'results' => []];
        if (trim((string) ($this->configService->getConfig($company, self::ACCESS_TOKEN_CONFIG) ?? '')) === '') {
            $summary['skipped_reason'] = 'not_connected';
            return $summary;
        }
        if (!$dryRun && !self::priceEnabled($this->configService->getConfig($company, self::PRICE_ENABLED_CONFIG))) {
            $summary['skipped_reason'] = 'price_disabled';
            return $summary;
        }

        foreach ($this->eligibleRanges($company, $productInventoryIds) as $productId => $range) {
            if ($limit-- <= 0) {
                break;
            }
            if ($correctToFloor !== null) {
                if (!in_array($productId, $correctToFloor, true)) {
                    continue;
                }
                $itemId = $this->remoteItemId($productId);
                if ($itemId !== '' && $range['floor_price'] !== null) {
                    $this->snapshotPrices = [$itemId => (float) $range['floor_price']];
                }
            }
            // Estimated cost never sets a price (#664): no raise, no range pushed, only the lowering corrections.
            if (!$range['real_cost']) {
                $result = $this->holdWithoutRealCost($productId, $range, $dryRun, $company);
                $summary[$result['status']] = ($summary[$result['status']] ?? 0) + 1;
                $summary['results'][] = $result;
                continue;
            }
            // Competition/catalog policy (api-platform-products#72): may move the minimum, never below the ERP minimum.
            $policy = $this->policyDecision($company, $productId, $range['minimum']);
            if ($policy !== null && ($policy['action'] ?? '') === 'set_minimum' && ($policy['mode'] ?? '') === 'apply') {
                $range['minimum'] = (float) $policy['new_minimum'];
                $range['maximum'] = max($range['maximum'], $range['minimum']);
            }
            $result = $this->pushProduct($company, $productId, $range['minimum'], $range['maximum'], $dryRun);
            if ($policy !== null) {
                $result['policy'] = $policy;
                if (!$dryRun) {
                    $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'pricing_policy',
                        json_encode($policy + ['result' => $result['status']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'text', 'mercadolivre');
                }
            }
            $summary[$result['status']] = ($summary[$result['status']] ?? 0) + 1;
            if ($policy !== null) {
                $key = 'policy_' . ($policy['action'] === 'set_minimum' ? $policy['mode'] . '_' . ($policy['rule'] ?? 'none') : ($policy['reason'] ?? 'none'));
                $summary['policy'][$key] = ($summary['policy'][$key] ?? 0) + 1;
            }
            $summary['results'][] = $result;
        }

        return $summary;
    }

    private ?MercadoLivreCompetitionStore $competitionStore = null;
    /** @var array{0: mixed, 1: mixed}|null company config and product overrides of the price automation (#72) */
    private ?array $policySettings = null;

    /**
     * Decision of the competition/catalog policy for one product (api-platform-products#72), as the registry line
     * (MercadoLivreAutoPricingPolicy::record). Null when the products package does not have the policy or the
     * listing was never read (no competition reading = nothing to decide).
     *
     * Facts: the ERP minimum is the current minimum (and the floor, since the cost is only an estimate: the policy
     * never lowers below it). The raise of a listing outside the catalog is only applied when the company saved
     * its own outsideCatalog rule in the screen; with the default it stays a suggestion.
     *
     * @return array<string, mixed>|null
     */
    private function policyDecision(People $company, int $productId, float $erpMinimum): ?array
    {
        $policyClass = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingPolicy';
        $settingsClass = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingSettings';
        if (!class_exists($policyClass) || !class_exists($settingsClass)) {
            return null;
        }
        $this->competitionStore ??= new MercadoLivreCompetitionStore($this->entityManager, $this->extraDataService);
        $reading = $this->competitionStore->find($productId);
        if (!is_array($reading) || ($reading['status'] ?? '') === '') {
            return null;
        }

        $this->policySettings ??= [
            $this->configService->getConfig($company, $settingsClass::CONFIG_KEY),
            $this->configService->getConfig($company, $settingsClass::OVERRIDES_KEY),
        ];
        $settings = $settingsClass::resolve($this->policySettings[0], $this->policySettings[1], $productId);
        $catalog = ($reading['no_data_reason'] ?? null) !== 'not_in_catalog';
        $decision = $policyClass::decide($settings, [
            'catalog' => $catalog,
            'current_price' => is_numeric($reading['our_price'] ?? null) ? (float) $reading['our_price'] : null,
            'current_minimum' => $erpMinimum,
            'competition' => [
                'status' => $reading['status'] ?? null,
                'price_to_win' => $reading['price_to_win'] ?? null,
                'best_competitor_price' => is_array($reading['best_competitor'] ?? null) ? ($reading['best_competitor']['price'] ?? null) : null,
            ],
            'total_cost' => null,
            'cost_proven' => false,
            'in_full' => false,
            'full_age_days' => null,
        ]);
        if (($decision['rule'] ?? null) === 'outside_catalog' && !self::companyHasOutsideCatalogRule($this->policySettings[0])) {
            $decision['mode'] = 'suggest';
        }
        $record = $policyClass::record($decision, (string) ($reading['item_id'] ?? ''), new \DateTimeImmutable());

        return $record + ['read_at' => $reading['read_at'] ?? null];
    }

    /** True when the company config of the price automation has its own outsideCatalog.abovePct (#72). */
    public static function companyHasOutsideCatalogRule(mixed $companyValue): bool
    {
        $value = is_string($companyValue) ? json_decode($companyValue, true) : $companyValue;

        return is_array($value) && is_array($value['outsideCatalog'] ?? null) && is_numeric($value['outsideCatalog']['abovePct'] ?? null);
    }

    /** @return array<int, array{minimum: float, maximum: float, floor: bool, floor_price: ?float, real_cost: bool}> one range per product (highest minimum wins) */
    private function eligibleRanges(People $company, ?array $productInventoryIds): array
    {
        $sql = "SELECT pi.id, pi.product_id, pi.minimum_price, pi.maximum_price, p.price_floor,
                       JSON_UNQUOTE(JSON_EXTRACT(pi.auto_manage_log, '$.price_floor_active')) AS floor_active,
                       JSON_UNQUOTE(JSON_EXTRACT(pi.auto_manage_log, '$.cost_source')) AS cost_source
                FROM product_inventory pi
                INNER JOIN product p ON p.id = pi.product_id
                INNER JOIN inventory i ON i.id = pi.inventory_id
                WHERE p.company_id = ? AND pi.auto_manage_price = 1 AND pi.minimum_price > 0
                  AND (i.type = 'fulfillment' OR EXISTS (
                        SELECT 1 FROM product_showcase_inventory psi INNER JOIN product_showcase ps ON ps.id = psi.product_showcase_id
                        WHERE psi.inventory_id = i.id AND ps.integration_key = 'mercadolivre'))";
        $params = [(int) $company->getId()];
        if ($productInventoryIds !== null) {
            $ids = array_values(array_filter(array_map('intval', $productInventoryIds)));
            if ($ids === []) {
                return [];
            }
            $sql .= ' AND pi.id IN (' . implode(',', $ids) . ')';
        }

        $ranges = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative($sql, $params) as $row) {
            $productId = (int) $row['product_id'];
            $minimum = (float) $row['minimum_price'];
            $maximum = max($minimum, (float) $row['maximum_price']);
            $floor = in_array(strtolower((string) $row['floor_active']), ['true', '1'], true);
            $floorPrice = is_numeric($row['price_floor'] ?? null) && (float) $row['price_floor'] > 0 ? (float) $row['price_floor'] : null;
            // Every stock of the product must come from a real cost: one estimated stock holds the product.
            $realCost = MercadoLivrePricingAutomation::hasRealCost($row['cost_source'] ?? null, $floor) && ($ranges[$productId]['real_cost'] ?? true);
            if (!isset($ranges[$productId]) || $minimum > $ranges[$productId]['minimum']) {
                $ranges[$productId] = ['minimum' => $minimum, 'maximum' => $maximum, 'floor' => $floor || ($ranges[$productId]['floor'] ?? false), 'floor_price' => $floorPrice, 'real_cost' => $realCost];
            } else {
                $ranges[$productId]['floor'] = $ranges[$productId]['floor'] || $floor;
                $ranges[$productId]['real_cost'] = $realCost;
            }
        }

        return $ranges;
    }

    private function pushProduct(People $company, int $productId, float $minimum, float $maximum, bool $dryRun = false): array
    {
        $itemId = $this->remoteItemId($productId);
        $result = ['product_id' => $productId, 'item_id' => $itemId, 'min_price' => $minimum, 'max_price' => $maximum];
        if ($itemId === '') {
            return $result + ['status' => 'skipped', 'error' => 'missing_item_id'];
        }

        // Only a range from a real cost gets here (#664): the snapshot floor of api-platform-products#48 (price of the
        // listing when the automation was turned on) no longer lifts the minimum, so a listing lowered on purpose
        // (Full burn) is never pushed back up to that old price.
        [$minimum, $maximum] = MercadoLivrePricingAutomation::floorRange($minimum, $maximum, null);
        $livePrice = $dryRun || $this->snapshotPrices !== null ? $this->livePrice($company, $itemId) : null;
        $result['min_price'] = $minimum;
        $result['max_price'] = $maximum;
        $result['live_price'] = $livePrice;
        $result['raises_price'] = $livePrice !== null && $minimum > $livePrice + 0.004;

        $path = '/pricing-automation/items/' . rawurlencode($itemId) . '/automation';
        $current = $this->client->requestApi('GET', $path, [], $company);
        if ($dryRun) {
            if (MercadoLivrePricingAutomation::currentRule(is_array($current) ? $current : null) === null
                && $this->pickItemRule($company, $itemId) === null) {
                if (!$result['raises_price'] && $livePrice !== null && ($target = MercadoLivrePricingAutomation::correctionTarget($livePrice, $minimum, $this->snapshotPrice($itemId))) !== null) {
                    return $result + ['status' => 'would_correct', 'new_price' => $target, 'error' => 'item_not_automatizable'];
                }
                return $result + ['status' => $result['raises_price'] ? 'would_raise_price' : 'would_keep', 'error' => 'item_not_automatizable'];
            }
            return $result + [
                'status' => MercadoLivrePricingAutomation::isInSync($current, $minimum, $maximum) ? 'unchanged' : 'would_push',
                'current_automation' => is_array($current) && MercadoLivrePricingAutomation::currentRule($current) !== null
                    ? ['rule_id' => MercadoLivrePricingAutomation::currentRule($current), 'min_price' => $current['min_price'] ?? null, 'max_price' => $current['max_price'] ?? null]
                    : null,
            ];
        }
        if (MercadoLivrePricingAutomation::isInSync($current, $minimum, $maximum)) {
            $this->remember($productId, 'unchanged', null, $minimum, $maximum);
            return $result + ['status' => 'unchanged'];
        }

        $rule = MercadoLivrePricingAutomation::currentRule($current);
        $response = null;
        if ($rule !== null) {
            $response = $this->client->requestApi('PUT', $path, ['json' => MercadoLivrePricingAutomation::payload($rule, $minimum, $maximum)], $company);
        } else {
            $rule = $this->pickItemRule($company, $itemId);
            if ($rule === null) {
                return $this->raiseWithoutAutomation($company, $productId, $itemId, $minimum, $maximum, $livePrice, $result);
            }
            $payload = MercadoLivrePricingAutomation::payload($rule, $minimum, $maximum);
            if ($payload !== null) {
                $response = $this->client->requestApi('POST', $path, ['json' => $payload], $company)
                    // Already created between the GET and the POST: update it instead.
                    ?? $this->client->requestApi('PUT', $path, ['json' => $payload], $company);
            }
        }

        if (!is_array($response) || ($response['_request_failed'] ?? false)) {
            $error = $rule === null ? 'item_not_automatizable' : 'api_error' . $this->lastErrorText();
            $this->remember($productId, 'failed', $error, $minimum, $maximum);
            return $result + ['status' => 'failed', 'error' => $error];
        }

        $this->remember($productId, 'pushed', null, $minimum, $maximum);
        return $result + ['status' => 'pushed', 'rule_id' => $rule, 'automation_status' => $response['status'] ?? null];
    }

    /** @var array<string, float>|null */
    private ?array $snapshotPrices = null;

    private function snapshotPrice(string $itemId): ?float
    {
        return $this->snapshotPrices !== null && isset($this->snapshotPrices[$itemId]) ? (float) $this->snapshotPrices[$itemId] : null;
    }

    /**
     * Closed listings of the products with auto price, and the safe relink to the active listing of the same
     * product (same SELLER_SKU/seller_custom_field or user product, one candidate, not linked to another product).
     */
    public function relinkClosed(People $company, bool $dryRun = true): array
    {
        $sellerId = trim((string) ($this->configService->getConfig($company, 'mercado-livre-user-id') ?? ''), "\" \n");
        // item id => owner product, and duplicate => main product (merge-duplicates "merged_into").
        $owners = [];
        $mergedInto = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id, de.data_value, ef.field_name FROM extra_data de INNER JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE ef.context = ? AND ef.field_name IN ('id', 'merged_into') AND de.entity_name = 'Product' ORDER BY de.id",
            [self::CONTEXT]
        ) as $row) {
            if ($row['field_name'] === 'id') {
                $owners[(string) $row['data_value']] = (int) $row['entity_id'];
            } elseif (is_numeric($row['data_value'])) {
                $mergedInto[(int) $row['entity_id']] = (int) $row['data_value'];
            }
        }
        foreach ((new MercadoLivreListingStore($this->entityManager))->listings((int) $company->getId()) as $listing) {
            $owners[$listing['item_id']] ??= $listing['product_id'];
        }
        $linked = array_map('strval', array_keys($owners));
        $summary = ['closed' => 0, 'relinked' => 0, 'would_relink' => 0, 'not_safe' => 0, 'dry_run' => $dryRun, 'results' => []];
        foreach (array_keys($this->eligibleRanges($company, null)) as $productId) {
            $itemId = $this->remoteItemId($productId);
            if ($itemId === '') {
                continue;
            }
            $closed = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,status,title,user_product_id,seller_custom_field,attributes']], $company);
            if (!is_array($closed) || ($closed['status'] ?? '') !== 'closed') {
                continue;
            }
            $summary['closed']++;
            $sku = MercadoLivrePricingAutomation::itemSku($closed);
            $up = trim((string) ($closed['user_product_id'] ?? ''));
            $ids = [];
            if ($sellerId !== '') {
                $queries = [];
                if ($sku !== '') {
                    $queries[] = ['seller_sku' => $sku];
                    $queries[] = ['sku' => $sku];
                }
                if ($up !== '') {
                    $queries[] = ['user_product_id' => $up];
                }
                foreach ($queries as $query) {
                    $search = $this->client->requestApi('GET', '/users/' . rawurlencode($sellerId) . '/items/search', ['query' => $query], $company);
                    foreach ((array) ($search['results'] ?? []) as $id) {
                        $ids[(string) $id] = true;
                    }
                }
            }
            unset($ids[$itemId]);
            $candidates = [];
            foreach (array_keys($ids) as $id) {
                $body = $this->client->requestApi('GET', '/items/' . rawurlencode((string) $id), ['query' => ['attributes' => 'id,status,title,user_product_id,seller_custom_field,attributes']], $company);
                if (is_array($body) && isset($body['id'])) {
                    $candidates[] = $body;
                }
            }
            // A listing of a duplicate already merged into this product is not "linked to another product".
            $linkedElsewhere = array_values(array_filter($linked, static fn (string $id): bool => ($owners[$id] ?? 0) !== $productId && ($mergedInto[$owners[$id] ?? 0] ?? null) !== $productId));
            $target = MercadoLivrePricingAutomation::relinkTarget($closed, $candidates, $linkedElsewhere);
            $row = [
                'product_id' => $productId, 'closed_item' => $itemId, 'title' => (string) ($closed['title'] ?? ''), 'sku' => $sku, 'user_product' => $up,
                'candidates' => array_map(static fn(array $c): string => $c['id'] . ':' . ($c['status'] ?? '') . (isset($owners[(string) $c['id']]) ? ':product' . $owners[(string) $c['id']] : ''), $candidates),
                'target' => $target,
            ];
            if ($target === null) {
                $summary['not_safe']++;
            } elseif ($dryRun) {
                $summary['would_relink']++;
            } else {
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'id', $target, 'text', 'mercadolivre');
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'relinked_from', $itemId . '@' . date('c'), 'text', 'mercadolivre');
                $row['floor'] = $this->refloor($company, $productId, $target);
                $linked[] = $target;
                $summary['relinked']++;
            }
            $summary['results'][] = $row;
        }

        return $summary;
    }

    /**
     * Floor of a relinked product = price of the active listing today (the closed listing price is not the price of
     * the product today). Only products that have a floor.
     */
    private function refloor(People $company, int $productId, string $itemId): ?float
    {
        $price = $this->livePrice($company, $itemId);
        if ($price === null || $price <= 0) {
            return null;
        }
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ? AND price_floor IS NOT NULL',
            [number_format($price, 2, '.', ''), date('Y-m-d H:i:s'), $productId]
        );

        return $price;
    }

    /** Re-floors the products relinked before (extra data relinked_from) with the price of their listing today. */
    /** @param array<int, float> $prices explicit floor per product (e.g. the listing price before the first push) */
    public function refloorRelinked(People $company, bool $dryRun = true, array $prices = []): array
    {
        $out = ['products' => 0, 'dry_run' => $dryRun, 'results' => []];
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id, p.price_floor FROM extra_data de INNER JOIN extra_fields ef ON ef.id = de.extra_fields_id
               INNER JOIN product p ON p.id = de.entity_id
              WHERE ef.context = ? AND ef.field_name = 'relinked_from' AND de.entity_name = 'Product' AND de.data_value <> '' AND p.company_id = ?",
            [self::CONTEXT, (int) $company->getId()]
        );
        foreach ($rows as $row) {
            $productId = (int) $row['entity_id'];
            $itemId = $this->remoteItemId($productId);
            $price = $itemId !== '' ? $this->livePrice($company, $itemId) : null;
            if (isset($prices[$productId]) && $prices[$productId] > 0) {
                $price = round((float) $prices[$productId], 2);
                if (!$dryRun) {
                    $this->entityManager->getConnection()->executeStatement(
                        'UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ? AND price_floor IS NOT NULL',
                        [number_format($price, 2, '.', ''), date('Y-m-d H:i:s'), $productId]
                    );
                }
            } elseif (!$dryRun && $itemId !== '') {
                $price = $this->refloor($company, $productId, $itemId);
            }
            $out['products']++;
            $out['results'][] = ['product_id' => $productId, 'item_id' => $itemId, 'previous_floor' => $row['price_floor'] !== null ? (float) $row['price_floor'] : null, 'floor' => $price];
        }

        return $out;
    }

    /**
     * Product whose ERP range comes from an estimated or unknown cost (#664, Luiz 2027-01-01: "estimado não existe
     * mais"): nothing is raised and no range is pushed; the listing keeps its current price and the product is
     * flagged (pricing_automation_status = needs_real_cost) to reconcile or create the real cost. Only the explicit
     * lowering corrections of the command (--correct-from / --correct-to-floor) still apply, and they never raise.
     *
     * @param array{minimum: float, maximum: float, floor: bool, floor_price: ?float, real_cost: bool} $range
     */
    private function holdWithoutRealCost(int $productId, array $range, bool $dryRun, People $company): array
    {
        $itemId = $this->remoteItemId($productId);
        $result = ['product_id' => $productId, 'item_id' => $itemId, 'min_price' => $range['minimum'], 'max_price' => $range['maximum'],
            'floor' => $range['floor'], 'floor_price' => $range['floor_price'], 'raises_price' => false];
        if ($itemId === '') {
            return $result + ['status' => 'skipped', 'error' => 'missing_item_id'];
        }
        $target = null;
        if ($this->snapshotPrice($itemId) !== null) {
            $livePrice = $this->livePrice($company, $itemId);
            $result['live_price'] = $livePrice;
            $target = $livePrice !== null ? MercadoLivrePricingAutomation::correctionTarget($livePrice, 0.0, $this->snapshotPrice($itemId)) : null;
        }
        if ($target === null) {
            if (!$dryRun) {
                $this->remember($productId, 'needs_real_cost', 'estimated_cost_never_sets_price', $range['minimum'], $range['maximum']);
            }
            return $result + ['status' => 'needs_real_cost', 'error' => 'estimated_cost_never_sets_price'];
        }
        if ($dryRun) {
            return $result + ['status' => 'would_correct', 'new_price' => $target];
        }
        $response = $this->client->requestApi('PUT', '/items/' . rawurlencode($itemId), ['json' => $this->pricePayload($company, $itemId, $target)], $company);
        if (!is_array($response) || ($response['_request_failed'] ?? false)) {
            $error = 'price_correction_failed' . $this->lastErrorText();
            $this->remember($productId, 'failed', $error, $range['minimum'], $range['maximum']);
            return $result + ['status' => 'failed', 'error' => $error];
        }
        $this->remember($productId, 'price_corrected', 'estimated_cost_never_sets_price', $range['minimum'], $range['maximum']);
        return $result + ['status' => 'price_corrected', 'new_price' => $target];
    }

    private function pickItemRule(People $company, string $itemId): ?string
    {
        return MercadoLivrePricingAutomation::pickRule(
            $this->client->requestApi('GET', '/pricing-automation/items/' . rawurlencode($itemId) . '/rules', [], $company)
        );
    }

    /**
     * Listing that Mercado Livre does not automate: the price goes up to the minimum when it is below it, and is
     * never lowered (api-platform-integration: raise-only fallback).
     */
    private function raiseWithoutAutomation(People $company, int $productId, string $itemId, float $minimum, float $maximum, ?float $livePrice, array $result): array
    {
        $livePrice ??= $this->livePrice($company, $itemId);
        $result['live_price'] = $livePrice;
        $result['raises_price'] = $livePrice !== null && $minimum > $livePrice + 0.004;
        if ($livePrice === null) {
            $this->remember($productId, 'failed', 'live_price_unavailable', $minimum, $maximum);
            return $result + ['status' => 'failed', 'error' => 'live_price_unavailable'];
        }
        if (!MercadoLivrePricingAutomation::shouldRaise($livePrice, $minimum)) {
            $target = MercadoLivrePricingAutomation::correctionTarget($livePrice, $minimum, $this->snapshotPrice($itemId));
            if ($target === null) {
                $this->remember($productId, 'kept', 'item_not_automatizable', $minimum, $maximum);
                return $result + ['status' => 'kept', 'error' => 'item_not_automatizable'];
            }
            $response = $this->client->requestApi('PUT', '/items/' . rawurlencode($itemId), ['json' => $this->pricePayload($company, $itemId, $target)], $company);
            if (!is_array($response) || ($response['_request_failed'] ?? false)) {
                $error = 'price_correction_failed' . $this->lastErrorText();
                $this->remember($productId, 'failed', $error, $minimum, $maximum);
                return $result + ['status' => 'failed', 'error' => $error];
            }
            $this->remember($productId, 'price_corrected', null, $minimum, $maximum);
            return $result + ['status' => 'price_corrected', 'new_price' => $target];
        }
        $response = $this->client->requestApi('PUT', '/items/' . rawurlencode($itemId), ['json' => $this->pricePayload($company, $itemId, round($minimum, 2))], $company);
        if (!is_array($response) || ($response['_request_failed'] ?? false)) {
            $error = 'price_update_failed' . $this->lastErrorText();
            $this->remember($productId, 'failed', $error, $minimum, $maximum);
            return $result + ['status' => 'failed', 'error' => $error];
        }
        $this->remember($productId, 'price_raised', null, $minimum, $maximum);
        return $result + ['status' => 'price_raised', 'new_price' => round($minimum, 2)];
    }

    /** Listings with variations take the price on every variation; the rest on the item. */
    private function pricePayload(People $company, string $itemId, float $price): array
    {
        $item = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,variations']], $company);
        $variations = is_array($item) && is_array($item['variations'] ?? null) ? $item['variations'] : [];

        return MercadoLivrePricingAutomation::pricePayload($variations, $price);
    }

    private function lastErrorText(): string
    {
        $error = method_exists($this->client, 'getLastError') ? $this->client->getLastError() : null;
        if (!is_array($error)) {
            return '';
        }
        $body = is_array($error['body'] ?? null) ? $error['body'] : [];
        $causes = [];
        foreach ((array) ($body['cause'] ?? []) as $cause) {
            $causes[] = is_array($cause) ? (string) ($cause['code'] ?? $cause['message'] ?? '') : (string) $cause;
        }
        $text = trim(implode(' ', array_filter([(string) ($error['status'] ?? ''), (string) ($body['error'] ?? ''), (string) ($body['message'] ?? ''), implode(',', array_filter($causes))])));

        return $text === '' ? '' : ':' . str_replace([';', "\n"], [',', ' '], mb_substr($text, 0, 200));
    }

    /** Current price of the listing on Mercado Livre, or null when it could not be read. */
    public function livePrice(People $company, string $itemId): ?float
    {
        $item = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,price,status']], $company);
        if (!is_array($item) || ($item['_request_failed'] ?? false) || !is_numeric($item['price'] ?? null)) {
            return null;
        }

        return round((float) $item['price'], 2);
    }

    /**
     * Snapshot of the current Mercado Livre price of every listing of the company that sells with auto price on
     * (with or without a range yet): the floor reference and the revert source.
     *
     * @return list<array{product_id: int, item_id: string, price: ?float, status: ?string, automation: ?array}>
     */
    public function snapshot(People $company): array
    {
        $rows = [];
        foreach ($this->autoPriceProducts($company) as $productId) {
            $itemId = $this->remoteItemId($productId);
            if ($itemId === '') {
                continue;
            }
            $item = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,price,status']], $company);
            $automation = $this->client->requestApi('GET', '/pricing-automation/items/' . rawurlencode($itemId) . '/automation', [], $company);
            $rule = MercadoLivrePricingAutomation::currentRule(is_array($automation) ? $automation : null);
            $rows[] = [
                'product_id' => $productId,
                'item_id' => $itemId,
                'price' => is_array($item) && is_numeric($item['price'] ?? null) ? round((float) $item['price'], 2) : null,
                'status' => is_array($item) ? ($item['status'] ?? null) : null,
                'automation' => $rule !== null ? ['rule_id' => $rule, 'min_price' => $automation['min_price'] ?? null, 'max_price' => $automation['max_price'] ?? null] : null,
            ];
        }

        return $rows;
    }

    /**
     * Revert from a snapshot: listings that had no automation get it removed and their price back; listings that
     * had one get the old range back.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function restore(People $company, array $rows, bool $dryRun = false): array
    {
        $summary = ['restored' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => $dryRun, 'results' => []];
        foreach ($rows as $row) {
            $itemId = trim((string) ($row['item_id'] ?? ''));
            $price = is_numeric($row['price'] ?? null) ? (float) $row['price'] : null;
            if ($itemId === '' || $price === null || $price <= 0) {
                $summary['skipped']++;
                continue;
            }
            $path = '/pricing-automation/items/' . rawurlencode($itemId) . '/automation';
            $old = is_array($row['automation'] ?? null) ? $row['automation'] : null;
            $result = ['item_id' => $itemId, 'price' => $price, 'action' => $old ? 'restore_range' : 'delete_automation_and_price'];
            if ($dryRun) {
                $summary['results'][] = $result;
                continue;
            }
            if ($old) {
                $payload = MercadoLivrePricingAutomation::payload((string) $old['rule_id'], (float) $old['min_price'], (float) $old['max_price']);
                $response = $payload ? $this->client->requestApi('PUT', $path, ['json' => $payload], $company) : null;
            } else {
                $this->client->requestApi('DELETE', $path, [], $company);
                $response = $this->client->requestApi('PUT', '/items/' . rawurlencode($itemId), ['json' => ['price' => $price]], $company);
            }
            $ok = is_array($response) && !($response['_request_failed'] ?? false);
            $summary[$ok ? 'restored' : 'failed']++;
            $summary['results'][] = $result + ['ok' => $ok];
        }

        return $summary;
    }

    /** Products with a stock selling on Mercado Livre (ML showcase or Full) and auto price on. @return list<int> */
    private function autoPriceProducts(People $company): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT pi.product_id
               FROM product_inventory pi
               INNER JOIN product p ON p.id = pi.product_id
               INNER JOIN inventory i ON i.id = pi.inventory_id
              WHERE p.company_id = ? AND p.active = 1 AND pi.auto_manage_price = 1
                AND (i.type = 'fulfillment' OR EXISTS (
                      SELECT 1 FROM product_showcase_inventory psi INNER JOIN product_showcase ps ON ps.id = psi.product_showcase_id
                      WHERE psi.inventory_id = i.id AND ps.integration_key = 'mercadolivre'))
              ORDER BY pi.product_id",
            [(int) $company->getId()]
        ));
    }

    private function remoteItemId(int $productId): string
    {
        foreach (['id', 'code'] as $field) {
            $value = trim((string) ($this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, $field) ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function remember(int $productId, string $status, ?string $error, float $minimum, float $maximum): void
    {
        $values = [
            'pricing_automation_status' => $status,
            'pricing_automation_error' => $error ?? '',
            'pricing_automation_at' => date('c'),
            'pricing_automation_min' => number_format($minimum, 2, '.', ''),
            'pricing_automation_max' => number_format($maximum, 2, '.', ''),
        ];
        foreach ($values as $field => $value) {
            $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, $field, $value, 'text', 'mercadolivre');
        }
    }

    /** Missing or empty = on; 0, false, off or no = off. */
    public static function priceEnabled(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        $value = strtolower(trim((string) (is_bool($value) ? ($value ? '1' : '0') : $value), "\" \t\n"));

        return $value === '' || !in_array($value, ['0', 'false', 'off', 'no'], true);
    }
}
