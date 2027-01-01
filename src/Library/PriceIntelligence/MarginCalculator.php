<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Real margin of reselling a supplier item in a channel (api-platform-integration#576 and #604). Pure.
 *
 *   landed cost = supplier price x (1 + import tax% + other%) + freight per unit
 *   profit      = sale price - landed cost - sale price x (fee% + tax%) - fixed fee - shipping
 *   margin%     = profit / sale price
 *
 * $channel is the ChannelFees shape plus tax_percent: the fixed fee follows the API bands of the price (or the flat
 * fixed_fee without bands) and the shipping is paid by the seller only from shipping_from on.
 */
final class MarginCalculator
{
    /**
     * @param array<string, mixed> $item supplier item (price_brl, price_usd)
     * @param array<string, mixed> $cost IntelligenceSettings cost block
     * @return array{landed_cost: float, import_tax: float, other: float, freight: float, warnings: list<string>}|null null without a supplier price in BRL
     */
    public static function landedCost(array $item, array $cost, string $category = '', bool $imported = true): ?array
    {
        $price = $item['price_brl'] ?? null;
        if (!is_numeric($price) || (float) $price <= 0) {
            return null;
        }
        $price = (float) $price;
        $tax = $imported ? round($price * $cost['import_tax_percent'] / 100, 2) : 0.0;
        $other = round($price * $cost['other_percent'] / 100, 2);
        $freight = (float) $cost['freight_per_unit'];
        $warnings = [];
        if ($imported) {
            $warnings[] = 'requires_invoice';
            $usd = (float) ($item['price_usd'] ?? 0);
            if ($usd > 0 && $cost['quota_usd'] > 0 && $usd > $cost['quota_usd']) {
                $warnings[] = 'unit_above_land_quota';
            }
            if (in_array(strtolower($category), $cost['anvisa_categories'], true)) {
                $warnings[] = 'requires_anvisa';
            }
        }

        return ['landed_cost' => round($price + $tax + $other + $freight, 2), 'import_tax' => $tax, 'other' => $other, 'freight' => round($freight, 2), 'warnings' => $warnings];
    }

    /** @return array{sale_price: float, fees: float, fixed_fee: float, shipping: float, profit: float, margin_percent: float} */
    public static function margin(float $salePrice, float $landedCost, array $channel): array
    {
        $fees = round($salePrice * ($channel['fee_percent'] + $channel['tax_percent']) / 100, 2);
        $fixed = self::fixedFee($salePrice, $channel);
        $shipping = self::shipping($salePrice, $channel);
        $profit = round($salePrice - $landedCost - $fees - $fixed - $shipping, 2);

        return [
            'sale_price' => round($salePrice, 2),
            'fees' => $fees,
            'fixed_fee' => $fixed,
            'shipping' => $shipping,
            'profit' => $profit,
            'margin_percent' => $salePrice > 0 ? round($profit / $salePrice * 100, 2) : 0.0,
        ];
    }

    /** Lowest sale price that yields the margin (0 = break-even floor). Null when fees plus margin reach 100%. */
    public static function priceFor(float $marginPercent, float $landedCost, array $channel): ?float
    {
        $keep = 1 - ($channel['fee_percent'] + $channel['tax_percent'] + $marginPercent) / 100;
        if ($keep <= 0) {
            return null;
        }
        // Fixed fee and shipping change with the price band: try every combination and keep the cheapest consistent one.
        $fixedOptions = array_unique([0.0, (float) $channel['fixed_fee'], ...array_map(static fn (array $band): float => (float) $band['fixed_fee'], $channel['fixed_fee_bands'] ?? [])]);
        $candidates = [];
        foreach ($fixedOptions as $fixed) {
            foreach ([0.0, (float) $channel['shipping_cost']] as $shipping) {
                $price = ceil(($landedCost + $fixed + $shipping) / $keep * 100 - 0.000001) / 100;
                if (self::fixedFee($price, $channel) <= $fixed && self::shipping($price, $channel) <= $shipping) {
                    $candidates[] = $price;
                }
            }
        }

        return $candidates === [] ? null : min($candidates);
    }

    private static function fixedFee(float $price, array $channel): float
    {
        foreach ($channel['fixed_fee_bands'] ?? [] as $band) {
            if ($price + 0.001 >= (float) $band['price_from'] && ($band['price_to'] === null || $price <= (float) $band['price_to'] + 0.001)) {
                return (float) $band['fixed_fee'];
            }
        }

        return (float) $channel['fixed_fee'];
    }

    private static function shipping(float $price, array $channel): float
    {
        return $price >= $channel['shipping_from'] ? (float) $channel['shipping_cost'] : 0.0;
    }
}
