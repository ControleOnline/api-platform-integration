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
        private readonly MercadoLivreFullAgeService $fullAges,
        private readonly MercadoLivrePromotionsApi $promotions,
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
            // Real cost: the ERP minimum is the floor, also for a listing in Full burn (Luiz 2027-01-01 18:10: never
            // sold below the known total cost). The burn only goes below it through the policy burn ceiling, which
            // needs the proven Full age and total cost (api-platform-integration#767, api-platform-products#26).
            // Competition/catalog policy (api-platform-products#72): may move the minimum, never below the ERP minimum.
            $policy = $this->policyDecision($company, $productId, $range);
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
            $applied = !in_array($result['status'], ['failed', 'skipped'], true);
            if (!$dryRun && $applied) {
                $this->rememberBurnStage($productId, $policy);
            }
            // Promotions come out of the same calculation (#767): never below the minimum just pushed nor the total cost.
            if ($applied && ($result['item_id'] ?? '') !== '') {
                $promotion = $this->promotionStep($company, $productId, (string) $result['item_id'], (float) $result['min_price'], $policy, $dryRun);
                if ($promotion !== null) {
                    $result['promotion'] = $promotion;
                    $key = 'promotion_' . $promotion['action'] . '_' . ($promotion['result'] ?? $promotion['reason'] ?? 'none');
                    $summary['promotions'][$key] = ($summary['promotions'][$key] ?? 0) + 1;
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
    private function policyDecision(People $company, int $productId, array $range): ?array
    {
        $policyClass = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingPolicy';
        $settings = $this->productSettings($company, $productId);
        if ($settings === null || !class_exists($policyClass)) {
            return null;
        }
        $this->competitionStore ??= new MercadoLivreCompetitionStore($this->entityManager, $this->extraDataService);
        $reading = $this->competitionStore->find($productId);
        $hasReading = is_array($reading) && ($reading['status'] ?? '') !== '';

        // Full burn facts (#767): proven age in Full and the total cost proven by the real components (products#26).
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $burn = (array) ($settings['fullBurn'] ?? []);
        $days = !empty($range['in_full']) ? MercadoLivreFullBurn::ageDays($this->fullAges->find($productId), $now) : null;
        $stage = MercadoLivreFullBurn::stage($burn, $days);
        if (!$hasReading && $stage === null) {
            return null; // nothing to decide: no competition reading and no burn
        }
        $reading = $hasReading ? $reading : [];
        $cost = MercadoLivreFullBurn::costFacts($range['components'] ?? null, $range['pricing_status'] ?? null, (float) ($range['cost_minimum'] ?? $range['minimum']), (bool) $range['real_cost']);
        $ourPrice = is_numeric($reading['our_price'] ?? null) ? (float) $reading['our_price'] : null;
        $reference = null;
        if ($stage !== null) {
            // The band discount is accumulated over ONE reference price (the price when the burn started), so a
            // new trigger never compounds the discount over a price the burn already lowered.
            $state = $this->fullAges->findState($productId);
            $reference = is_numeric($state['reference_price'] ?? null) && (float) $state['reference_price'] > 0
                ? (float) $state['reference_price']
                : ($ourPrice ?? (($item = $this->remoteItemId($productId)) !== '' ? $this->livePrice($company, $item) : null));
        }

        $decision = $policyClass::decide(MercadoLivreFullBurn::withDailyStep($settings, $days), [
            'catalog' => ($reading['no_data_reason'] ?? null) !== 'not_in_catalog',
            'current_price' => $stage !== null ? $reference : $ourPrice,
            'current_minimum' => (float) $range['minimum'],
            'competition' => [
                'status' => $reading['status'] ?? null,
                'price_to_win' => $reading['price_to_win'] ?? null,
                'best_competitor_price' => is_array($reading['best_competitor'] ?? null) ? ($reading['best_competitor']['price'] ?? null) : null,
            ],
            // Only the burn uses the total cost: the other rules keep the ERP minimum as their floor (it already
            // carries the margin of the real cost formula).
            'total_cost' => $stage !== null ? $cost['total_cost'] : null,
            'cost_proven' => $stage !== null && $cost['cost_proven'],
            'in_full' => $stage !== null,
            'full_age_days' => $days,
        ]);
        if (($decision['rule'] ?? null) === 'outside_catalog' && !self::companyHasOutsideCatalogRule($this->policySettings[0])) {
            $decision['mode'] = 'suggest';
        }
        $itemId = (string) ($reading['item_id'] ?? $this->remoteItemId($productId));
        $record = MercadoLivreFullBurn::guard($policyClass::record($decision, $itemId, $now), $cost['break_even']);
        $record['full'] = [
            'in_full' => !empty($range['in_full']),
            'age_days' => $days,
            'stage' => $stage,
            'reference_price' => $reference,
            'cost_proven' => $cost['cost_proven'],
            'total_cost' => $cost['total_cost'],
            'break_even' => $cost['break_even'],
            'burn_ceiling' => MercadoLivreFullBurn::ceiling($burn, $cost),
        ];

        return $record + ['read_at' => $reading['read_at'] ?? null];
    }

    /** Effective price automation settings of one product (#72), or null without the products package. @return array<string, mixed>|null */
    private function productSettings(People $company, int $productId): ?array
    {
        $settingsClass = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingSettings';
        if (!class_exists($settingsClass)) {
            return null;
        }
        $this->policySettings ??= [
            $this->configService->getConfig($company, $settingsClass::CONFIG_KEY),
            $this->configService->getConfig($company, $settingsClass::OVERRIDES_KEY),
        ];

        return $settingsClass::resolve($this->policySettings[0], $this->policySettings[1], $productId);
    }

    /**
     * Keeps the burn stage the worker processed, so the deadline trigger (MercadoLivreFullBurnRoutine) queues the
     * product again only when the next stage comes; the reference price stays for the whole burn.
     */
    private function rememberBurnStage(int $productId, ?array $policy): void
    {
        $full = is_array($policy['full'] ?? null) ? $policy['full'] : null;
        if ($full === null || empty($full['in_full'])) {
            return; // the Full stock was not in this batch: its burn state stays as it is
        }
        $previous = $this->fullAges->findState($productId);
        if ($full['stage'] === null) {
            if (($previous['stage'] ?? null) !== null) {
                $this->fullAges->storeState($productId, ['stage' => null, 'reference_price' => null, 'processed_at' => date('c')]);
            }
            return;
        }
        $this->fullAges->storeState($productId, [
            'stage' => $full['stage'],
            'reference_price' => $full['reference_price'],
            'age_days' => $full['age_days'],
            'new_minimum' => $policy['new_minimum'] ?? null,
            'processed_at' => date('c'),
        ]);
    }

    /**
     * Promotion step of the same routine (#767, settings `promotions` of products#72). It only writes when the
     * company saved its own promotions.pilot = on (like the outside catalog raise); with the default it is a
     * suggestion kept in the product extra data (pricing_promotion).
     *
     * @return array<string, mixed>|null
     */
    private function promotionStep(People $company, int $productId, string $itemId, float $minimum, ?array $policy, bool $dryRun): ?array
    {
        $settings = $this->productSettings($company, $productId);
        if ($settings === null || empty($settings['enabled']) || empty($settings['promotions']['pilot'])) {
            return null;
        }
        $breakEven = is_array($policy['full'] ?? null) && is_numeric($policy['full']['break_even'] ?? null) ? (float) $policy['full']['break_even'] : 0.0;
        $floor = max($minimum, $breakEven);
        $burnTarget = ($policy['rule'] ?? null) === 'full_burn' && is_numeric($policy['new_minimum'] ?? null) ? (float) $policy['new_minimum'] : null;

        $read = $this->promotions->getItemPromotions($company, $itemId);
        if (empty($read['success'])) {
            $plan = ['action' => 'none', 'reason' => 'read_failed', 'error' => $read['error'] ?? null];
        } else {
            $plan = MercadoLivrePromotionPilot::plan($settings['promotions'], (array) $read['promotions'], $floor, $burnTarget, null, new \DateTimeImmutable());
        }
        $plan['mode'] = self::companyHasPromotionPilot($this->policySettings[0], $this->policySettings[1], $productId) ? 'apply' : 'suggest';
        if (!$dryRun && $plan['mode'] === 'apply' && $plan['action'] === 'join') {
            $sent = $this->promotions->join($company, $itemId, $plan['request']);
            $plan['result'] = !empty($sent['success']) ? 'joined' : 'failed';
            $plan['error'] = $sent['error'] ?? null;
            $plan['after'] = $sent['after'] ?? null;
        } elseif (!$dryRun && $plan['mode'] === 'apply' && $plan['action'] === 'leave') {
            $sent = $this->promotions->leave($company, $itemId, (string) $plan['promotion_type'], $plan['promotion_id'] ?? null);
            $plan['result'] = !empty($sent['success']) ? 'left' : 'failed';
            $plan['error'] = $sent['error'] ?? null;
        }
        if (!$dryRun) {
            $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'pricing_promotion',
                json_encode($plan + ['item_id' => $itemId, 'at' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'text', 'mercadolivre');
        }

        return $plan;
    }

    /** True when the company config (or the product override) saved promotions.pilot = on explicitly (#767). */
    public static function companyHasPromotionPilot(mixed $companyValue, mixed $overridesValue = null, ?int $productId = null): bool
    {
        $decode = static fn (mixed $v): array => is_array($v) ? $v : (is_string($v) && $v !== '' && is_array($d = json_decode($v, true)) ? $d : []);
        $override = $productId !== null ? ($decode($overridesValue)[(string) $productId]['promotions']['pilot'] ?? null) : null;
        $value = $override ?? ($decode($companyValue)['promotions']['pilot'] ?? null);

        return $value === true || in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'true', 'on', 'yes', 'sim'], true);
    }

    /** True when the company config of the price automation has its own outsideCatalog.abovePct (#72). */
    public static function companyHasOutsideCatalogRule(mixed $companyValue): bool
    {
        $value = is_string($companyValue) ? json_decode($companyValue, true) : $companyValue;

        return is_array($value) && is_array($value['outsideCatalog'] ?? null) && is_numeric($value['outsideCatalog']['abovePct'] ?? null);
    }

    /** Products with an ERP range the price routine may push (same eligibility as syncCompany). @return list<int> */
    public function eligibleProductIds(People $company): array
    {
        return array_keys($this->eligibleRanges($company, null));
    }

    /** @return array<int, array{minimum: float, maximum: float, floor: bool, floor_price: ?float, real_cost: bool}> one range per product (highest minimum wins) */
    private function eligibleRanges(People $company, ?array $productInventoryIds): array
    {
        $sql = "SELECT pi.id, pi.product_id, pi.minimum_price, pi.maximum_price, p.price_floor,
                       JSON_UNQUOTE(JSON_EXTRACT(pi.auto_manage_log, '$.price_floor_active')) AS floor_active,
                       JSON_UNQUOTE(JSON_EXTRACT(pi.auto_manage_log, '$.cost_source')) AS cost_source,
                       JSON_UNQUOTE(JSON_EXTRACT(pi.auto_manage_log, '$.pricing_status')) AS pricing_status,
                       JSON_EXTRACT(pi.auto_manage_log, '$.price_components') AS price_components,
                       i.type AS inventory_type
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
            $isFull = $row['inventory_type'] === 'fulfillment';
            $components = is_string($row['price_components'] ?? null) ? json_decode($row['price_components'], true) : null;
            // Cost components of the burn (#767): the Full stock's own components win, else the stock of the range.
            $cost = ['components' => is_array($components) ? $components : null, 'pricing_status' => $row['pricing_status'] !== null ? (string) $row['pricing_status'] : null, 'cost_minimum' => $minimum];
            $previous = $ranges[$productId] ?? null;
            if ($previous === null || $minimum > $previous['minimum']) {
                $ranges[$productId] = ['minimum' => $minimum, 'maximum' => $maximum, 'floor' => $floor || ($previous['floor'] ?? false), 'floor_price' => $floorPrice, 'real_cost' => $realCost,
                    'in_full' => $isFull || ($previous['in_full'] ?? false)]
                    + ($previous !== null && !empty($previous['cost_from_full']) && !$isFull ? array_intersect_key($previous, ['components' => 1, 'pricing_status' => 1, 'cost_minimum' => 1, 'cost_from_full' => 1]) : $cost + ['cost_from_full' => $isFull]);
            } else {
                $ranges[$productId]['floor'] = $ranges[$productId]['floor'] || $floor;
                $ranges[$productId]['real_cost'] = $realCost;
                $ranges[$productId]['in_full'] = $ranges[$productId]['in_full'] || $isFull;
                if ($isFull && empty($ranges[$productId]['cost_from_full'])) {
                    $ranges[$productId] = $cost + ['cost_from_full' => true] + $ranges[$productId];
                }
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


    /** Mercado Livre item id linked to the product (extra data id, or code), or an empty string. */
    public function remoteItemId(int $productId): string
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
