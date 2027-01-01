<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Per-company settings of the price intelligence (config "price-intelligence", api-platform-integration#576/#604),
 * edited on the screen. Pure: fills the defaults and drops anything out of range.
 *
 * Channel fees are never kept here: they come from the API of each marketplace (ChannelFees). A channel without a
 * connected account has no fees and therefore no calculated price (owner rule, 01/01/2027). Per channel the company
 * keeps its own tax, the automatic adjustment below the competitor ("undercut", e.g. Shopee R$10 and ML R$15 on
 * the same product) and the registered competitors; with "only_registered" only their offers count.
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
    public const CHANNEL_AMAZON = 'amazon';
    private const CHANNELS = [
        self::CHANNEL_MERCADO_LIVRE => 'Mercado Livre',
        self::CHANNEL_SHOPEE => 'Shopee',
        self::CHANNEL_AMAZON => 'Amazon',
    ];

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
            $channel = [
                'enabled' => (bool) ($input['enabled'] ?? isset(self::CHANNELS[$key])),
                'label' => mb_substr(trim((string) ($input['label'] ?? self::CHANNELS[$key] ?? $key)), 0, 60),
                // Company tax on a sale of the channel; null = the company tax of the automatic price (#664).
                'tax_percent' => isset($input['tax_percent']) && is_numeric($input['tax_percent']) ? self::number($input['tax_percent'], 0, 0, 90) : null,
                'undercut' => self::number($input['undercut'] ?? null, 0, 0, 100000),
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
