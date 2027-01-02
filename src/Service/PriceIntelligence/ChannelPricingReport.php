<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\People;
use ControleOnline\Library\PriceIntelligence\ChannelFees;
use ControleOnline\Library\PriceIntelligence\ChannelPricing;
use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;

/**
 * Before/after report of the per channel pricing (api-platform-integration#604): for every product and channel, the
 * current price, the floor, the target next to that channel's competitor, the margin before and after and the
 * deviation. Only reads and writes nothing: applying the price belongs to the single pricing routine of #664.
 */
class ChannelPricingReport
{
    public function __construct(
        private readonly PriceIntelligenceService $intelligence,
        private readonly ChannelProducts $products,
        private readonly CompetitorPriceService $competitorPrices,
    ) {
    }

    /** @return array{generated_at: string, writes: bool, summary: array<string, mixed>, rows: list<array<string, mixed>>} */
    public function build(People $company, ?int $productId = null): array
    {
        $context = $this->intelligence->pricingContext($company);
        $settings = $context['settings'];
        $competitor = $this->competitorPrices->all((int) $company->getId(), $settings);
        $packaging = (float) $settings['cost']['packaging'];
        $rows = [];
        foreach ($this->products->of($company, $productId) as $product) {
            $base = $product['real_cost'] === null ? null : round($product['real_cost'] + $packaging, 2);
            foreach ($settings['channels'] as $key => $channel) {
                if (!$channel['enabled']) {
                    continue;
                }
                $found = $competitor[$key][$product['ref']]['price'] ?? null;
                $found = is_numeric($found) ? (float) $found : null;
                $head = ['product_id' => $product['product_id'], 'name' => $product['name'], 'cost_source' => $product['cost_source'], 'channel' => $key, 'label' => $channel['label']];
                $plan = static fn (?array $fees, ?float $before): array => ChannelPricing::plan($base, $fees, (float) $channel['tax_percent'], $settings['min_margin_percent'], $channel['undercut'], $found, $before);
                if ($key !== IntelligenceSettings::CHANNEL_MERCADO_LIVRE) {
                    // Shopee (#352), Amazon (#613) and typed channels: no fee reader connected yet, no price.
                    $rows[] = $head + ['listing' => null] + $plan(null, null);
                    continue;
                }
                foreach ($product['mercadolivre'] as $listing) {
                    $before = is_numeric($listing['price'] ?? null) ? (float) $listing['price'] : null;
                    $rows[] = $head + ['listing' => $listing['item'] ?? null, 'logistic_type' => $listing['logistic_type'] ?? null]
                        + $plan(ChannelFees::mercadoLivreListing($listing, $context['snapshot']), $before);
                }
            }
        }

        return ['generated_at' => date('c'), 'writes' => false, 'summary' => self::summary($rows), 'rows' => $rows];
    }

    /** @param list<array<string, mixed>> $rows */
    private static function summary(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $channel = &$out[$row['channel']];
            $channel ??= ['rows' => 0, 'status' => [], 'raise' => 0, 'lower' => 0, 'margin_before_sum' => 0.0, 'margin_after_sum' => 0.0, 'priced' => 0];
            $channel['rows']++;
            $channel['status'][$row['status']] = ($channel['status'][$row['status']] ?? 0) + 1;
            if ($row['deviation'] !== null) {
                $channel['raise'] += $row['deviation'] > 0 ? 1 : 0;
                $channel['lower'] += $row['deviation'] < 0 ? 1 : 0;
                $channel['margin_before_sum'] += (float) $row['margin_before']['margin_percent'];
                $channel['margin_after_sum'] += (float) $row['margin_after']['margin_percent'];
                $channel['priced']++;
            }
            unset($channel);
        }
        foreach ($out as &$channel) {
            $channel['avg_margin_before'] = $channel['priced'] > 0 ? round($channel['margin_before_sum'] / $channel['priced'], 2) : null;
            $channel['avg_margin_after'] = $channel['priced'] > 0 ? round($channel['margin_after_sum'] / $channel['priced'], 2) : null;
            unset($channel['margin_before_sum'], $channel['margin_after_sum']);
        }

        return $out;
    }
}
