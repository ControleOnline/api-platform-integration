<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Per-company settings of the price intelligence (config "price-intelligence", api-platform-integration#576/#604),
 * edited on the screen. Pure: fills the defaults and drops anything out of range.
 *
 * Channel fees are what selling costs in that channel; competitors are the sellers registered per channel. With
 * "only_registered" the competitor price of the channel considers only their offers.
 */
final class IntelligenceSettings
{
    public const CONFIG = 'price-intelligence';
    public const CHANNEL_MERCADO_LIVRE = 'mercadolivre';
    public const CHANNEL_SHOPEE = 'shopee';

    private const COST = [
        'import_tax_percent' => 0.0, // Kim 31/12: tax, when any, is set on the quote itself
        'freight_per_unit' => 0.0,
        'other_percent' => 0.0,
        'quota_usd' => 500.0,
        'max_identical_units' => 0,
        'anvisa_categories' => ['perfume'],
    ];
    private const CHANNELS = [
        self::CHANNEL_MERCADO_LIVRE => ['label' => 'Mercado Livre', 'fee_percent' => null, 'fixed_fee' => 6.5, 'fixed_fee_below' => 79.0, 'shipping_cost' => 20.0, 'shipping_from' => 79.0, 'tax_percent' => 0.0],
        self::CHANNEL_SHOPEE => ['label' => 'Shopee', 'fee_percent' => 20.0, 'fixed_fee' => 4.0, 'fixed_fee_below' => 0.0, 'shipping_cost' => 0.0, 'shipping_from' => 0.0, 'tax_percent' => 0.0],
    ];
    /** Mercado Livre commission used when neither the screen nor the fee sync of the company has one. */
    public const ML_DEFAULT_FEE_PERCENT = 17.0;

    /** @return array<string, mixed> */
    public static function normalize(array $raw): array
    {
        $cost = (array) ($raw['cost'] ?? []);
        $channels = (array) ($raw['channels'] ?? []);
        $out = [
            'enabled' => !empty($raw['enabled']),
            'min_margin_percent' => self::number($raw['min_margin_percent'] ?? null, 20.0, 0, 95),
            'interval_days' => (int) self::number($raw['interval_days'] ?? null, 1, 1, 90),
            'max_items_per_run' => (int) self::number($raw['max_items_per_run'] ?? null, 50, 1, 500),
            'cost' => [
                'import_tax_percent' => self::number($cost['import_tax_percent'] ?? null, self::COST['import_tax_percent'], 0, 500),
                'freight_per_unit' => self::number($cost['freight_per_unit'] ?? null, self::COST['freight_per_unit'], 0, 100000),
                'other_percent' => self::number($cost['other_percent'] ?? null, self::COST['other_percent'], 0, 500),
                'quota_usd' => self::number($cost['quota_usd'] ?? null, self::COST['quota_usd'], 0, 1000000),
                'max_identical_units' => (int) self::number($cost['max_identical_units'] ?? null, 0, 0, 100000),
                'anvisa_categories' => self::strings($cost['anvisa_categories'] ?? self::COST['anvisa_categories']),
            ],
            'channels' => [],
        ];
        foreach (array_unique([...array_keys(self::CHANNELS), ...array_keys($channels)]) as $key) {
            $key = (string) $key;
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,29}$/', $key)) {
                continue;
            }
            $input = (array) ($channels[$key] ?? []);
            $base = self::CHANNELS[$key] ?? ['label' => $key, 'fee_percent' => 0.0, 'fixed_fee' => 0.0, 'fixed_fee_below' => 0.0, 'shipping_cost' => 0.0, 'shipping_from' => 0.0, 'tax_percent' => 0.0];
            $channel = [
                'enabled' => (bool) ($input['enabled'] ?? isset(self::CHANNELS[$key])),
                'label' => mb_substr(trim((string) ($input['label'] ?? $base['label'])), 0, 60),
                'fee_percent' => isset($input['fee_percent']) && is_numeric($input['fee_percent']) ? self::number($input['fee_percent'], 0, 0, 90) : $base['fee_percent'],
                'fixed_fee' => self::number($input['fixed_fee'] ?? null, $base['fixed_fee'], 0, 100000),
                'fixed_fee_below' => self::number($input['fixed_fee_below'] ?? null, $base['fixed_fee_below'], 0, 100000),
                'shipping_cost' => self::number($input['shipping_cost'] ?? null, $base['shipping_cost'], 0, 100000),
                'shipping_from' => self::number($input['shipping_from'] ?? null, $base['shipping_from'], 0, 100000),
                'tax_percent' => self::number($input['tax_percent'] ?? null, $base['tax_percent'], 0, 90),
                'only_registered' => !empty($input['only_registered']),
                'competitors' => [],
            ];
            foreach ((array) ($input['competitors'] ?? []) as $competitor) {
                $name = mb_substr(trim((string) ($competitor['name'] ?? '')), 0, 80);
                $seller = mb_substr(trim((string) ($competitor['seller_id'] ?? '')), 0, 40);
                if ($name !== '' || $seller !== '') {
                    $channel['competitors'][] = ['name' => $name !== '' ? $name : $seller, 'seller_id' => $seller];
                }
            }
            $out['channels'][$key] = $channel;
        }

        return $out;
    }

    private static function number(mixed $value, int|float $default, int|float $min, int|float $max): float
    {
        return round(is_numeric($value) ? min($max, max($min, (float) $value)) : (float) $default, 2);
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_unique(array_filter(array_map(static fn ($v): string => strtolower(trim((string) $v)), (array) $values))));
    }
}
