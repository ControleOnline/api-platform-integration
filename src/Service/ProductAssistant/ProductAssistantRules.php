<?php

namespace ControleOnline\Service\ProductAssistant;

/**
 * Pure rules of the product assistant (app-community#2141, api-platform-integration#564): the settings of
 * one company + app, and the purchase suggestion shown when a code is scanned. No database access, so every
 * rule is unit tested.
 *
 * Settings live in the company config `product-assistant` as {"apps": {"<APP_TYPE>": {...}}}. The button is
 * off by default for every company and app; when it is on, every item of the assistant is on by default.
 */
final class ProductAssistantRules
{
    public const CONFIG_KEY = 'product-assistant';
    public const TAB_SUMMARY = 'summary';
    public const TAB_DETAILS = 'details';

    /** Item => default tab. Order is the order shown in the assistant and in the settings page. */
    public const ITEMS = [
        'stock' => self::TAB_SUMMARY,
        'purchased' => self::TAB_SUMMARY,
        'suggestion' => self::TAB_SUMMARY,
        'addresses' => self::TAB_SUMMARY,
        'suppliers' => self::TAB_DETAILS,
        'last_purchases' => self::TAB_DETAILS,
    ];

    public static function normalizeApp(?string $app): string
    {
        $app = strtoupper(trim((string) $app));

        return preg_match('/^[A-Z0-9_-]{1,32}$/', $app) ? $app : '';
    }

    /**
     * Settings of one app merged over the defaults. Unknown keys are dropped and every value is typed, so a
     * hand-edited config never reaches the app malformed.
     *
     * @return array{app: string, enabled: bool, can_close: bool, overlay: bool, items: array<string, array{enabled: bool, tab: string}>}
     */
    public static function settingsFor(?array $config, string $app): array
    {
        $stored = is_array($config['apps'][$app] ?? null) ? $config['apps'][$app] : [];

        $items = [];
        foreach (self::ITEMS as $item => $tab) {
            $row = is_array($stored['items'][$item] ?? null) ? $stored['items'][$item] : [];
            $items[$item] = [
                'enabled' => array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true,
                'tab' => in_array($row['tab'] ?? null, [self::TAB_SUMMARY, self::TAB_DETAILS], true) ? $row['tab'] : $tab,
            ];
        }

        return [
            'app' => $app,
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'can_close' => (bool) ($stored['can_close'] ?? false),
            'overlay' => (bool) ($stored['overlay'] ?? false),
            'items' => $items,
        ];
    }

    /** Whole config with the settings of $app replaced by $input (normalized); other apps are kept. */
    public static function withApp(?array $config, string $app, array $input): array
    {
        $config = is_array($config) ? $config : [];
        $config['apps'] = is_array($config['apps'] ?? null) ? $config['apps'] : [];
        $settings = self::settingsFor(['apps' => [$app => $input]], $app);
        unset($settings['app']);
        $config['apps'][$app] = $settings;

        return $config;
    }

    /**
     * Purchase suggestion of the scanned product, same formula as the auto management (AutoManageCalculator,
     * api-platform-products#27) over the own stocks: position = available + transit − reserved + bought
     * (the larger of the purchases counter and the open purchase orders). It buys only when the position is
     * under the minimum, up to the maximum. The Full commitment is left out: the assistant answers "how many
     * to buy for my own stock".
     *
     * @param list<array{available?: mixed, transit?: mixed, reserved?: mixed, purchases?: mixed, minimum?: mixed, maximum?: mixed}> $ownRows
     * @return array{quantity: int, position: float, minimum: int, maximum: int, reason: string}
     */
    public static function suggestion(array $ownRows, float $openPurchases): array
    {
        $sum = static fn (string $key): float => array_sum(array_map(static fn (array $row): float => (float) ($row[$key] ?? 0), $ownRows));
        $minimum = (int) $sum('minimum');
        $maximum = (int) $sum('maximum');
        // Same as AutoManageCalculator::stockPosition()/purchaseNeed() (products module), kept here because this
        // module's CI autoloads only its own src/.
        $position = $sum('available') + $sum('transit') - $sum('reserved') + max($sum('purchases'), $openPurchases);
        $quantity = $minimum > 0 && $position < $minimum
            ? max(0, (int) ceil(round(max($maximum, $minimum) - $position, 6)))
            : 0;

        return [
            'quantity' => $quantity,
            'position' => round($position, 4),
            'minimum' => $minimum,
            'maximum' => $maximum,
            'reason' => $minimum <= 0 ? 'no_minimum' : ($quantity > 0 ? 'below_minimum' : 'enough'),
        ];
    }

    /**
     * Stock block: own totals plus one line per warehouse (the Full apart, as in the picking lookup).
     *
     * @param list<array<string, mixed>> $rows product_inventory rows with inventory_id, name, available, reserved, transit, minimum, maximum, fulfillment
     */
    public static function stock(array $rows): array
    {
        $own = array_values(array_filter($rows, static fn (array $row): bool => empty($row['fulfillment'])));
        $sum = static fn (string $key): float => array_sum(array_map(static fn (array $row): float => (float) ($row[$key] ?? 0), $own));

        return [
            'available' => $sum('available'),
            'reserved' => $sum('reserved'),
            'transit' => $sum('transit'),
            'minimum' => (int) $sum('minimum'),
            'maximum' => (int) $sum('maximum'),
            'by_inventory' => array_map(static fn (array $row): array => [
                'inventory_id' => (int) ($row['inventory_id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'available' => (float) ($row['available'] ?? 0),
                'fulfillment' => !empty($row['fulfillment']),
            ], $rows),
        ];
    }
}
