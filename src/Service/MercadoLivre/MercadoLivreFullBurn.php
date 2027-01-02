<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Full burn inside the single Mercado Livre price routine (api-platform-integration#767).
 * Nothing here talks to Mercado Livre or the database, so every rule is unit tested.
 *
 * - Age: only a PROVEN age of the stock in Full is used. It comes from the real Full stock operations
 *   (MercadoLivreFull::estimateAge, FIFO over the inbound receptions and outflows of the last 12 months). When the
 *   operations do not explain every unit in Full, or nothing was received, the age is not proven and no burn band
 *   is applied (no band is ever invented).
 * - Stage: band key (band1/band2/band3) plus the day inside a "daily" band. A stage change is the burn deadline:
 *   only that stock is queued for the price worker.
 * - Cost: the total cost is the ERP minimum of the stock computed from real components (api-platform-products#26).
 *   The burn goes down to the burn ceiling (total cost - ceilingBelowCostPct) and never below the break-even price
 *   (real cost + packaging + fixed fee, grossed up by channel fee + taxes): owner rule 2027-01-01 18:10, a product is
 *   never sold below its known total cost.
 */
final class MercadoLivreFullBurn
{
    /** Product extra data (context MercadoLivre) holding the last proven age record (JSON). */
    public const AGE_FIELD = 'full_age';
    /** Product extra data holding the burn stage already processed and the burn reference price (JSON). */
    public const STATE_FIELD = 'full_burn_state';
    public const MONTH_DAYS = 30;
    /** Accumulated discount never passes this, whatever the daily steps add up to. */
    private const MAX_DISCOUNT_PCT = 95.0;
    /** extra_data.data_value is varchar(255) and part of a unique key (api-platform-common), so it cannot grow. */
    public const STORED_MAX_LENGTH = 255;
    /** Fields of an age record the readers use (ageDays, the routine read_at order, diagnostics). */
    private const STORED_AGE_KEYS = ['item_id', 'proven', 'days', 'received_at', 'available', 'reason', 'units_unexplained', 'read_at'];

    /**
     * JSON of an age or burn state record that fits extra_data.data_value (api-platform-integration#767, DBA review).
     * The per-inventory detail of an age record is dropped (only its count is kept); a record that still does not fit
     * loses its optional fields, so the stored value is always valid JSON and never truncated by MySQL.
     *
     * @param array<string, mixed> $record
     */
    public static function storable(array $record, bool $ageRecord): string
    {
        if ($ageRecord) {
            $compact = array_intersect_key($record, array_flip(self::STORED_AGE_KEYS));
            if (is_array($record['inventories'] ?? null)) {
                $compact['inventories'] = count($record['inventories']);
            }
            $record = $compact;
        }
        $encode = static fn (array $r): string => (string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = $encode($record);
        foreach (['inventories', 'units_unexplained', 'available', 'item_id', 'age_days', 'new_minimum', 'reason'] as $optional) {
            if (strlen($json) <= self::STORED_MAX_LENGTH) {
                break;
            }
            unset($record[$optional]);
            $json = $encode($record);
        }

        return $json;
    }

    /**
     * Proven age record of one inventory_id from MercadoLivreFullApi::stockAge.
     *
     * @param array<string, mixed> $stockAge
     * @return array<string, mixed>
     */
    public static function provenAge(array $stockAge, \DateTimeImmutable $now): array
    {
        $base = ['inventory_id' => $stockAge['inventory_id'] ?? null, 'read_at' => $now->format('c'), 'proven' => false];
        if (empty($stockAge['success']) || !is_array($stockAge['age'] ?? null)) {
            return $base + ['reason' => 'read_failed', 'error' => $stockAge['error'] ?? null];
        }
        $age = $stockAge['age'];
        $available = (int) ($age['available'] ?? 0);
        $base['available'] = $available;
        if ($available <= 0) {
            return $base + ['reason' => 'no_stock_in_full'];
        }
        if ((int) ($age['units_older_than_window'] ?? 0) > 0) {
            // Units the operations do not explain: their entry date is unknown, so the age is not proven.
            return $base + ['reason' => 'units_not_explained_by_operations', 'units_unexplained' => (int) $age['units_older_than_window']];
        }
        if (!is_numeric($age['oldest_known_days'] ?? null)) {
            return $base + ['reason' => 'no_inbound_operation'];
        }
        $days = max(0, (int) $age['oldest_known_days']);

        return [
            'proven' => true,
            'days' => $days,
            'received_at' => $now->setTime(0, 0)->modify('-' . $days . ' days')->format('Y-m-d'),
            'operations_read' => (int) ($stockAge['operations_read'] ?? 0),
        ] + $base;
    }

    /**
     * One record per product from the records of its inventory_ids (one per variation): the oldest proven unit
     * wins, and an inventory with stock but without proven age makes the whole product unproven.
     *
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    public static function mergeAges(array $records, \DateTimeImmutable $now): array
    {
        $withStock = array_values(array_filter($records, static fn (array $r): bool => ($r['available'] ?? 0) > 0));
        if ($withStock === []) {
            $failed = array_values(array_filter($records, static fn (array $r): bool => ($r['reason'] ?? '') === 'read_failed'));

            return ['proven' => false, 'reason' => $records === [] ? 'not_in_full' : ($failed !== [] ? 'read_failed' : 'no_stock_in_full'), 'read_at' => $now->format('c'), 'inventories' => $records];
        }
        foreach ($withStock as $record) {
            if (empty($record['proven'])) {
                return ['proven' => false, 'reason' => $record['reason'] ?? 'not_proven', 'read_at' => $now->format('c'), 'inventories' => $records];
            }
        }
        usort($withStock, static fn (array $a, array $b): int => (int) $b['days'] <=> (int) $a['days']);
        $oldest = $withStock[0];

        return [
            'proven' => true,
            'days' => (int) $oldest['days'],
            'received_at' => $oldest['received_at'],
            'available' => array_sum(array_map(static fn (array $r): int => (int) $r['available'], $withStock)),
            'read_at' => $now->format('c'),
            'inventories' => $records,
        ];
    }

    /** Days in Full today from a stored proven record; null when the age is not proven. */
    public static function ageDays(?array $record, \DateTimeImmutable $now): ?int
    {
        if (!is_array($record) || empty($record['proven']) || !is_string($record['received_at'] ?? null)) {
            return null;
        }
        $received = \DateTimeImmutable::createFromFormat('!Y-m-d', $record['received_at'], $now->getTimezone());
        if ($received === false) {
            return null;
        }
        $days = (int) $received->diff($now->setTime(0, 0))->format('%r%a');

        return $days >= 0 ? $days : null;
    }

    /**
     * Band of an age, same boundaries as MercadoLivreAutoPricingPolicy::band (past the last band stays in it).
     *
     * @param array<string, mixed> $fullBurn
     */
    public static function bandKey(array $fullBurn, ?int $days): ?string
    {
        if ($days === null || $days < 0) {
            return null;
        }
        $months = $days / self::MONTH_DAYS;
        $bands = (array) ($fullBurn['bands'] ?? []);
        foreach (['band1', 'band2', 'band3'] as $key) {
            if (isset($bands[$key]) && $months >= (float) $bands[$key]['fromMonths'] && $months < (float) $bands[$key]['toMonths']) {
                return $key;
            }
        }
        $last = $bands['band3'] ?? null;

        return is_array($last) && $months >= (float) $last['fromMonths'] ? 'band3' : null;
    }

    /** Days already spent inside a "daily" band (0 on the day it starts); null when the band is not daily. */
    public static function daysInDailyBand(array $fullBurn, ?int $days): ?int
    {
        $key = self::bandKey($fullBurn, $days);
        $band = $key !== null ? ($fullBurn['bands'][$key] ?? null) : null;
        if (!is_array($band) || empty($band['daily'])) {
            return null;
        }

        return max(0, (int) $days - (int) round((float) $band['fromMonths'] * self::MONTH_DAYS));
    }

    /**
     * Burn stage of an age: "band2", or "band3:d4" in a daily band. Null = no burn (off or age not proven).
     *
     * @param array<string, mixed> $fullBurn
     */
    public static function stage(array $fullBurn, ?int $days): ?string
    {
        if (empty($fullBurn['enabled'])) {
            return null;
        }
        $key = self::bandKey($fullBurn, $days);
        if ($key === null) {
            return null;
        }
        $daily = self::daysInDailyBand($fullBurn, $days);

        return $daily === null ? $key : $key . ':d' . $daily;
    }

    /** Burn deadline reached: the stage today differs from the stage the price worker last processed. */
    public static function due(array $fullBurn, ?int $days, ?string $processedStage): bool
    {
        $stage = self::stage($fullBurn, $days);

        return $stage !== null && $stage !== $processedStage;
    }

    /**
     * Settings with the daily step of the current daily band added to its discount (the policy itself only knows the
     * accumulated band discount): band3 15% + dailyStepPct x days inside band3.
     *
     * @param array<string, mixed> $settings effective settings (MercadoLivreAutoPricingSettings::resolve)
     * @return array<string, mixed>
     */
    public static function withDailyStep(array $settings, ?int $days): array
    {
        $burn = (array) ($settings['fullBurn'] ?? []);
        $key = self::bandKey($burn, $days);
        $inBand = self::daysInDailyBand($burn, $days);
        if ($key === null || $inBand === null || $inBand === 0) {
            return $settings;
        }
        $discount = (float) ($burn['bands'][$key]['discountPct'] ?? 0) + max(0.0, (float) ($burn['dailyStepPct'] ?? 0)) * $inBand;
        $settings['fullBurn']['bands'][$key]['discountPct'] = min(self::MAX_DISCOUNT_PCT, round($discount, 4));

        return $settings;
    }

    /**
     * Total cost facts of one stock from the components the ERP stored (auto_manage_log.price_components).
     *
     * @param array<string, mixed>|null $components
     * @return array{total_cost: ?float, cost_proven: bool, break_even: ?float}
     */
    public static function costFacts(?array $components, ?string $pricingStatus, float $erpMinimum, bool $realCost): array
    {
        $none = ['total_cost' => null, 'cost_proven' => false, 'break_even' => null];
        if (!$realCost || $pricingStatus !== 'ok' || !is_array($components) || $erpMinimum <= 0) {
            return $none;
        }
        $cost = is_numeric($components['cost'] ?? null) ? (float) $components['cost'] : 0.0;
        if ($cost <= 0 || !is_numeric($components['fee_pct'] ?? null) || !is_numeric($components['tax_pct'] ?? null)) {
            return $none;
        }
        $pct = (float) $components['fee_pct'] + (float) $components['tax_pct'] + (float) ($components['extra_tax_pct'] ?? 0);
        $share = 1 - $pct / 100;
        if ($share <= 0.05) {
            return $none;
        }
        $unit = $cost + max(0.0, (float) ($components['packaging'] ?? 0)) + max(0.0, (float) ($components['fixed_fee'] ?? 0));

        return [
            'total_cost' => round($erpMinimum, 2),
            'cost_proven' => true,
            // Rounded up to the cent: the price that exactly covers the cost never rounds below it.
            'break_even' => ceil(round($unit / $share * 100, 6)) / 100,
        ];
    }

    /**
     * Burn ceiling: total cost - ceilingBelowCostPct, never below the break-even price. Null without proven cost.
     *
     * @param array<string, mixed> $fullBurn
     * @param array{total_cost: ?float, cost_proven: bool, break_even: ?float} $costFacts
     */
    public static function ceiling(array $fullBurn, array $costFacts): ?float
    {
        if (empty($costFacts['cost_proven']) || $costFacts['total_cost'] === null) {
            return null;
        }
        $ceiling = round($costFacts['total_cost'] * (1 - max(0.0, (float) ($fullBurn['ceilingBelowCostPct'] ?? 0)) / 100), 2);

        return max($ceiling, (float) ($costFacts['break_even'] ?? 0));
    }

    /**
     * Last guard on the policy decision (registry line of MercadoLivreAutoPricingPolicy::record): a new minimum below
     * the break-even price is raised to it, so the burn ceiling never goes below the known total cost.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function guard(array $record, ?float $breakEven): array
    {
        // The burn only lowers (#664: a listing in burn is never pushed back up): a burn target above the minimum
        // already there changes nothing.
        if (($record['rule'] ?? null) === 'full_burn' && ($record['action'] ?? '') === 'set_minimum'
            && is_numeric($record['new_minimum'] ?? null) && is_numeric($record['previous_minimum'] ?? null)
            && (float) $record['new_minimum'] > (float) $record['previous_minimum']) {
            return ['action' => 'none', 'reason' => 'burn_never_raises', 'burn_target' => $record['new_minimum'],
                'new_minimum' => $record['previous_minimum']] + $record;
        }
        if ($breakEven === null || ($record['action'] ?? '') !== 'set_minimum' || !is_numeric($record['new_minimum'] ?? null)
            || (float) $record['new_minimum'] >= $breakEven) {
            return $record;
        }
        $record['new_minimum'] = $breakEven;
        $record['floor'] = max((float) ($record['floor'] ?? 0), $breakEven);
        $record['floor_blocked'] = true;
        $record['reason'] = 'below_total_cost';
        if (is_numeric($record['previous_minimum'] ?? null) && abs((float) $record['previous_minimum'] - $breakEven) < 0.01) {
            $record['action'] = 'none';
        }

        return $record;
    }
}
