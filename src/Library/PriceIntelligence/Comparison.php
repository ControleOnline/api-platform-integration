<?php

namespace ControleOnline\Library\PriceIntelligence;

/** Supplier cost x competitor price per channel: margin, worth buying and best channel (api-platform-integration#604). Pure. */
final class Comparison
{
    /**
     * @param list<array<string, mixed>> $supplierItems each with ref, name, price_brl, price_usd, source, category, imported
     * @param array<string, array<string, array<string, mixed>>> $competitor channel => ref => collected price
     * @param array<string, mixed> $settings normalized, with fee_percent resolved for every channel
     * @return list<array<string, mixed>> best margin first; items without any competitor price go last
     */
    public static function opportunities(array $supplierItems, array $competitor, array $settings): array
    {
        $rows = [];
        foreach ($supplierItems as $item) {
            $cost = MarginCalculator::landedCost($item, $settings['cost'], (string) ($item['category'] ?? ''), (bool) ($item['imported'] ?? true));
            if ($cost === null) {
                continue;
            }
            $channels = [];
            $best = null;
            foreach ($settings['channels'] as $key => $channel) {
                if (!$channel['enabled']) {
                    continue;
                }
                $found = $competitor[$key][$item['ref']] ?? null;
                if (!is_array($found) || !is_numeric($found['price'] ?? null) || (float) $found['price'] <= 0) {
                    continue;
                }
                $result = ['channel' => $key, 'label' => $channel['label']]
                    + MarginCalculator::margin((float) $found['price'], $cost['landed_cost'], $channel)
                    + [
                        'floor_price' => MarginCalculator::priceFor(0, $cost['landed_cost'], $channel),
                        'min_price' => MarginCalculator::priceFor($settings['min_margin_percent'], $cost['landed_cost'], $channel),
                        'competitor' => ['title' => $found['title'] ?? null, 'url' => $found['url'] ?? null, 'seller' => $found['seller'] ?? null, 'offers' => $found['offers'] ?? null, 'collected_at' => $found['collected_at'] ?? null],
                    ];
                $result['worth_buying'] = $result['margin_percent'] >= $settings['min_margin_percent'] && $result['profit'] > 0;
                $channels[] = $result;
                if ($best === null || $result['profit'] > $best['profit']) {
                    $best = $result;
                }
            }
            $previous = $item['previous_price_brl'] ?? null;
            $rows[] = [
                'ref' => $item['ref'],
                'source' => $item['source'],
                'name' => $item['name'],
                'link' => $item['link'] ?? null,
                'thumbnail' => $item['thumbnail'] ?? null,
                'category' => $item['category'] ?? null,
                'supplier_price' => (float) $item['price_brl'],
                'previous_supplier_price' => $previous,
                'cost_dropped' => is_numeric($previous) && (float) $item['price_brl'] < (float) $previous,
                'collected_at' => $item['collected_at'] ?? null,
                'cost' => $cost,
                'channels' => $channels,
                'best_channel' => $best['channel'] ?? null,
                'best_profit' => $best['profit'] ?? null,
                'best_margin_percent' => $best['margin_percent'] ?? null,
                'worth_buying' => $best === null ? null : $best['worth_buying'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['best_margin_percent'] === null, -($a['best_margin_percent'] ?? 0)] <=> [$b['best_margin_percent'] === null, -($b['best_margin_percent'] ?? 0)]);

        return $rows;
    }
}
