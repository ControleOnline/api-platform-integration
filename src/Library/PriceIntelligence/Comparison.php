<?php

namespace ControleOnline\Library\PriceIntelligence;

/** Supplier cost x competitor price per channel: margin, worth buying and best channel (api-platform-integration#604). Pure. */
final class Comparison
{
    /**
     * @param list<array<string, mixed>> $supplierItems each with ref, name, price_brl, price_usd, source, category, imported
     * @param array<string, array<string, array<string, mixed>>> $competitor channel => ref => collected price
     * @param array<string, mixed> $settings normalized, with tax_percent and cost.packaging resolved
     * @param array<string, array<string, mixed>|null> $fees channel => ChannelFees (null = not read from the API)
     * @return list<array<string, mixed>> best margin first; items without any competitor price go last
     */
    public static function opportunities(array $supplierItems, array $competitor, array $settings, array $fees): array
    {
        $rows = [];
        foreach ($supplierItems as $item) {
            $cost = MarginCalculator::landedCost($item, $settings['cost'], (string) ($item['category'] ?? ''), (bool) ($item['imported'] ?? true));
            if ($cost === null) {
                continue;
            }
            $cost['packaging'] = round((float) ($settings['cost']['packaging'] ?? 0), 2);
            $cost['landed_cost'] = round($cost['landed_cost'] + $cost['packaging'], 2);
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
                $seen = ['title' => $found['title'] ?? null, 'url' => $found['url'] ?? null, 'seller' => $found['seller'] ?? null, 'offers' => $found['offers'] ?? null, 'collected_at' => $found['collected_at'] ?? null];
                if (($fees[$key] ?? null) === null) {
                    // No fees read from the channel API: show the competitor, calculate nothing (no invented fee).
                    $channels[] = ['channel' => $key, 'label' => $channel['label'], 'status' => ChannelPricing::NO_FEES, 'competitor_price' => (float) $found['price'], 'competitor' => $seen, 'worth_buying' => null];
                    continue;
                }
                $rules = ['tax_percent' => (float) $channel['tax_percent']] + $fees[$key];
                $plan = ChannelPricing::plan($cost['landed_cost'], $fees[$key], (float) $channel['tax_percent'], $settings['min_margin_percent'], $channel['undercut'], (float) $found['price'], null);
                $result = ['channel' => $key, 'label' => $channel['label'], 'status' => $plan['status'], 'fees_source' => $fees[$key]['source']]
                    + MarginCalculator::margin((float) $found['price'], $cost['landed_cost'], $rules)
                    + [
                        'floor_price' => MarginCalculator::priceFor(0, $cost['landed_cost'], $rules),
                        'min_price' => $plan['floor_price'],
                        'target_price' => $plan['target_price'],
                        'competitor' => $seen,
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
