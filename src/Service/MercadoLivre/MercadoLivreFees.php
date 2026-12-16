<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre fees and selling costs (api-platform-integration#251). No database or HTTP.
 *
 * Company config keys (documented for the price automation, api-platform-products):
 *  - mercado-livre-fees            JSON snapshot written by the queued job ml_fees_sync (daily routine
 *                                  mercadolivre_fees_sync): commissions by category × listing type, fixed fee bands
 *                                  by logistic type, seller paid shipping, Full billing, effective rate observed in
 *                                  the imported sales, updated_at.
 *  - mercado-livre-fees-items      JSON {"<product_id>": [{item, listing_type_id, category_id, logistic_type, flex,
 *                                  price, percentage_fee, fixed_fee, sale_fee_amount, shipping_cost, free_shipping}]}
 *  - mercado-livre-flex-cost       JSON {"per_delivery": float|null, "regions": [{name, zip_from, zip_to, cost}]}
 *                                  what the company pays its own courier per Flex delivery (edited on the screen).
 *  - product-packaging-default     JSON {"items": [{name, unit_cost, quantity}]} packaging of every package.
 *  - product-packaging-overrides   JSON {"<product_id>": float} packaging cost of one product (replaces the default).
 */
final class MercadoLivreFees
{
    public const CONFIG_FEES = 'mercado-livre-fees';
    public const CONFIG_ITEMS = 'mercado-livre-fees-items';
    public const CONFIG_FLEX = 'mercado-livre-flex-cost';
    public const CONFIG_PACKAGING = 'product-packaging-default';
    public const CONFIG_PACKAGING_OVERRIDES = 'product-packaging-overrides';

    /** Logistic types probed for the fixed fee table (official listing_prices doc). */
    public const FIXED_FEE_LOGISTICS = ['self_service', 'xd_drop_off', 'cross_docking', 'drop_off', 'fulfillment'];
    /** Price points probed for the fixed fee bands (BRL). */
    public const FIXED_FEE_PRICES = [9.99, 19.99, 29.99, 39.99, 49.99, 59.99, 69.99, 78.99, 79.0, 99.0, 149.0, 199.0];

    public const LISTING_TYPE_NAMES = ['gold_special' => 'Clássico', 'gold_pro' => 'Premium', 'free' => 'Grátis'];

    /** The entry of a listing_prices response for a listing type (the API answers an object or a list). */
    public static function pickListingPrice(mixed $response, ?string $listingTypeId = null): ?array
    {
        if (!is_array($response)) {
            return null;
        }
        $entries = array_is_list($response) ? $response : [$response];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !array_key_exists('sale_fee_amount', $entry)) {
                continue;
            }
            if ($listingTypeId === null || (string) ($entry['listing_type_id'] ?? '') === $listingTypeId) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array{percentage_fee: ?float, fixed_fee: float, sale_fee_amount: ?float, listing_type_name: ?string}|null */
    public static function saleFee(?array $entry): ?array
    {
        if ($entry === null) {
            return null;
        }
        $details = is_array($entry['sale_fee_details'] ?? null) ? $entry['sale_fee_details'] : [];

        return [
            'percentage_fee' => isset($details['percentage_fee']) && is_numeric($details['percentage_fee']) ? round((float) $details['percentage_fee'], 2) : null,
            'fixed_fee' => round((float) ($details['fixed_fee'] ?? 0), 2),
            'sale_fee_amount' => isset($entry['sale_fee_amount']) && is_numeric($entry['sale_fee_amount']) ? round((float) $entry['sale_fee_amount'], 2) : null,
            'listing_type_name' => isset($entry['listing_type_name']) ? (string) $entry['listing_type_name'] : null,
        ];
    }

    /**
     * Completes a listing row with what the imported sales of the product really paid (single product orders, per
     * unit): below the free shipping threshold the official API returns no fixed fee and no seller shipping for ME2
     * listings other than Flex, but the bills still carry them. The higher value wins, so the price never undercharges.
     *
     * @param array{orders?: int, units?: float, revenue?: float, fees?: float, shipping?: float}|null $observed
     */
    public static function applyObserved(array $row, ?array $observed): array
    {
        $row['fixed_fee_source'] = 'mercadolivre';
        $row['shipping_source'] = $row['shipping_cost'] !== null ? 'mercadolivre' : null;
        $units = (float) ($observed['units'] ?? 0);
        if ($observed === null || $units <= 0) {
            return $row;
        }
        $feesPerUnit = round((float) ($observed['fees'] ?? 0) / $units, 2);
        $shippingPerUnit = round((float) ($observed['shipping'] ?? 0) / $units, 2);
        $commission = (float) ($observed['revenue'] ?? 0) * (float) ($row['percentage_fee'] ?? 0) / 100 / $units;
        $extraPerUnit = round(max(0.0, $feesPerUnit - $commission), 2);
        $row['observed'] = [
            'orders' => (int) ($observed['orders'] ?? 0),
            'units' => round($units, 2),
            'fees_per_unit' => $feesPerUnit,
            'extra_fee_per_unit' => $extraPerUnit,
            'shipping_per_unit' => $shippingPerUnit,
        ];
        if ($row['percentage_fee'] !== null && $extraPerUnit > (float) ($row['fixed_fee'] ?? 0) + 0.05) {
            $row['fixed_fee'] = $extraPerUnit;
            $row['fixed_fee_source'] = 'observed';
        }
        if (($row['logistic_type'] ?? null) !== 'self_service' && $shippingPerUnit > (float) ($row['shipping_cost'] ?? 0) + 0.05) {
            $row['shipping_cost'] = $shippingPerUnit;
            $row['shipping_source'] = 'observed';
        }

        return $row;
    }

    /** Seller cost of a free shipping quote (/users/{id}/shipping_options/free): coverage.all_country.list_cost. */
    public static function shippingCost(mixed $response): ?float
    {
        $cost = is_array($response) ? ($response['coverage']['all_country']['list_cost'] ?? null) : null;

        return is_numeric($cost) ? round((float) $cost, 2) : null;
    }

    /**
     * Fixed fee bands from probed price points: consecutive points with the same fee become one band.
     *
     * @param array<string, float|null> $feeByPrice price (string key) => fixed fee
     * @return list<array{price_from: float, price_to: ?float, fixed_fee: float}>
     */
    public static function fixedFeeBands(array $feeByPrice): array
    {
        $points = [];
        foreach ($feeByPrice as $price => $fee) {
            if ($fee !== null && is_numeric($price)) {
                $points[] = [(float) $price, round((float) $fee, 2)];
            }
        }
        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $bands = [];
        foreach ($points as $index => [$price, $fee]) {
            $last = count($bands) - 1;
            if ($last >= 0 && abs($bands[$last]['fixed_fee'] - $fee) < 0.005) {
                continue;
            }
            if ($last >= 0) {
                $bands[$last]['price_to'] = round($price - 0.01, 2);
            }
            $bands[] = ['price_from' => $index === 0 ? 0.0 : $price, 'price_to' => null, 'fixed_fee' => $fee];
        }
        // A band starts where the previous probe left off (the exact edge is between two probes).
        for ($i = 1, $n = count($bands); $i < $n; $i++) {
            $bands[$i]['price_from'] = round(($bands[$i - 1]['price_to'] ?? 0) + 0.01, 2);
        }

        return $bands;
    }

    /** Fixed fee of a price in the bands of one logistic type. */
    public static function fixedFeeFor(array $bands, float $price): ?float
    {
        foreach ($bands as $band) {
            if ($price + 0.001 >= (float) $band['price_from'] && ($band['price_to'] === null || $price <= (float) $band['price_to'] + 0.001)) {
                return (float) $band['fixed_fee'];
            }
        }

        return null;
    }

    /** @param list<float|int|null> $values @return array{min: ?float, max: ?float, avg: ?float, count: int} */
    public static function stats(array $values): array
    {
        $values = array_values(array_filter($values, static fn ($v): bool => is_numeric($v)));
        if ($values === []) {
            return ['min' => null, 'max' => null, 'avg' => null, 'count' => 0];
        }

        return [
            'min' => round((float) min($values), 2),
            'max' => round((float) max($values), 2),
            'avg' => round(array_sum($values) / count($values), 2),
            'count' => count($values),
        ];
    }

    /** Logistic type of a listing, with Flex as an extra channel when the item has the self_service_in tag. */
    public static function itemLogistics(array $item): array
    {
        $shipping = is_array($item['shipping'] ?? null) ? $item['shipping'] : [];
        $type = (string) ($shipping['logistic_type'] ?? '');
        $tags = array_map('strval', (array) ($shipping['tags'] ?? []));

        return [
            'logistic_type' => $type !== '' ? $type : null,
            'flex' => $type === 'self_service' || in_array('self_service_in', $tags, true),
            'free_shipping' => !empty($shipping['free_shipping']),
            'mandatory_free_shipping' => in_array('mandatory_free_shipping', $tags, true),
            'mode' => (string) ($shipping['mode'] ?? ''),
        ];
    }

    public static function money(mixed $value): ?float
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        if (is_string($value)) {
            $value = trim(str_replace(['R$', ' '], '', $value));
            // "1.234,56" or "12,5"
            if (str_contains($value, ',')) {
                $value = str_replace(['.', ','], ['', '.'], $value);
            }
        }

        return is_numeric($value) && (float) $value >= 0 ? round((float) $value, 2) : null;
    }

    /** @return array{per_delivery: ?float, regions: list<array{name: string, zip_from: string, zip_to: string, cost: float}>} */
    public static function normalizeFlex(mixed $value): array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        $value = is_array($value) ? $value : [];
        $regions = [];
        foreach ((array) ($value['regions'] ?? []) as $region) {
            if (!is_array($region)) {
                continue;
            }
            $from = preg_replace('/\D/', '', (string) ($region['zip_from'] ?? '')) ?? '';
            $to = preg_replace('/\D/', '', (string) ($region['zip_to'] ?? '')) ?? '';
            $cost = self::money($region['cost'] ?? null);
            if ($cost === null || strlen($from) !== 8 || strlen($to) !== 8) {
                continue;
            }
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            $regions[] = ['name' => mb_substr(trim((string) ($region['name'] ?? '')), 0, 80), 'zip_from' => $from, 'zip_to' => $to, 'cost' => $cost];
        }

        return ['per_delivery' => self::money($value['per_delivery'] ?? null), 'regions' => $regions];
    }

    /** Cost of one own Flex delivery: the region of the buyer zip, else the value per delivery. */
    public static function flexCostFor(array $flex, ?string $zip = null): ?float
    {
        $zip = preg_replace('/\D/', '', (string) $zip) ?? '';
        if (strlen($zip) === 8) {
            foreach ((array) ($flex['regions'] ?? []) as $region) {
                if ($zip >= $region['zip_from'] && $zip <= $region['zip_to']) {
                    return (float) $region['cost'];
                }
            }
        }
        if (isset($flex['per_delivery']) && $flex['per_delivery'] !== null) {
            return (float) $flex['per_delivery'];
        }
        // Only regions configured: the average is the best guess for a listing (no buyer yet).
        $costs = array_column((array) ($flex['regions'] ?? []), 'cost');

        return $costs !== [] && $zip === '' ? round(array_sum($costs) / count($costs), 2) : null;
    }

    /** @return array{items: list<array{name: string, unit_cost: float, quantity: float}>} */
    public static function normalizePackaging(mixed $value): array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        $items = [];
        foreach ((array) (is_array($value) ? ($value['items'] ?? []) : []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = mb_substr(trim((string) ($item['name'] ?? '')), 0, 80);
            $quantity = self::money($item['quantity'] ?? 1) ?? 0.0;
            if ($name === '' && self::money($item['unit_cost'] ?? null) === null) {
                continue;
            }
            $items[] = ['name' => $name, 'unit_cost' => self::money($item['unit_cost'] ?? null) ?? 0.0, 'quantity' => $quantity];
        }

        return ['items' => $items];
    }

    public static function packagingTotal(array $packaging): float
    {
        $total = 0.0;
        foreach ((array) ($packaging['items'] ?? []) as $item) {
            $total += (float) ($item['unit_cost'] ?? 0) * (float) ($item['quantity'] ?? 0);
        }

        return round($total, 2);
    }

    /** @return array<string, float> product id => packaging cost */
    public static function normalizePackagingOverrides(mixed $value): array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        $overrides = [];
        foreach ((array) (is_array($value) ? $value : []) as $productId => $cost) {
            $money = self::money($cost);
            if ((int) $productId > 0 && $money !== null) {
                $overrides[(string) (int) $productId] = $money;
            }
        }

        return $overrides;
    }

    /**
     * Cost composition of one sale of a listing (all amounts per unit, BRL).
     *
     * @return array{price: float, lines: list<array{key: string, amount: ?float, pct: ?float, source: string}>, total_costs: float, margin: ?float, margin_pct: ?float, complete: bool}
     */
    public static function breakdown(float $price, ?float $commissionPct, ?float $fixedFee, ?float $shipping, string $shippingSource, ?float $packaging, string $packagingSource, ?float $productCost, string $costSource, float $taxPct = 0.0): array
    {
        $commission = $commissionPct !== null ? round($price * $commissionPct / 100, 2) : null;
        $tax = $taxPct > 0 ? round($price * $taxPct / 100, 2) : null;
        $lines = [
            ['key' => 'commission', 'amount' => $commission, 'pct' => $commissionPct, 'source' => 'mercadolivre'],
            ['key' => 'fixed_fee', 'amount' => $fixedFee, 'pct' => null, 'source' => 'mercadolivre'],
            ['key' => 'shipping', 'amount' => $shipping, 'pct' => null, 'source' => $shippingSource],
            ['key' => 'packaging', 'amount' => $packaging, 'pct' => null, 'source' => $packagingSource],
            ['key' => 'product_cost', 'amount' => $productCost, 'pct' => null, 'source' => $costSource],
        ];
        if ($tax !== null) {
            $lines[] = ['key' => 'tax', 'amount' => $tax, 'pct' => $taxPct, 'source' => 'config'];
        }
        $total = round(array_sum(array_map(static fn (array $line): float => (float) ($line['amount'] ?? 0), $lines)), 2);
        $complete = $commission !== null && $productCost !== null;
        $margin = $price > 0 ? round($price - $total, 2) : null;

        return [
            'price' => round($price, 2),
            'lines' => $lines,
            'total_costs' => $total,
            'margin' => $margin,
            'margin_pct' => $margin !== null && $price > 0 ? round($margin / $price * 100, 1) : null,
            'complete' => $complete,
        ];
    }
}
