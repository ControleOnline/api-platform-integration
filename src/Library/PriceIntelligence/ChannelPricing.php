<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Price of a product in ONE channel (api-platform-integration#604, owner rule of 01/01/2027). Pure.
 *
 *   base cost  = real purchase cost (NF-e, product.cost_price not estimated) + packaging; same for every channel
 *   floor      = lowest price where base cost + channel fees (API) + tax + minimum margin still fit
 *   target     = competitor price of THAT channel minus the channel's own adjustment ("undercut"), never below floor
 *
 * No channel fees (account not connected) or no real cost = no price: the status says why, nothing is invented.
 * Each channel is planned on its own; one ERP price never overrides the channels.
 */
final class ChannelPricing
{
    public const OK = 'ok';
    public const NO_COST = 'no_real_cost';
    public const NO_FEES = 'no_channel_fees';
    public const NO_COMPETITOR = 'no_competitor_price';
    public const FLOOR_ABOVE_COMPETITOR = 'floor_above_competitor';
    public const UNREACHABLE = 'fees_and_margin_reach_100';

    /**
     * @param array<string, mixed>|null $fees ChannelFees shape
     * @return array<string, mixed>
     */
    public static function plan(?float $baseCost, ?array $fees, float $taxPercent, float $minMarginPercent, float $undercut, ?float $competitorPrice, ?float $currentPrice): array
    {
        $row = [
            'status' => self::OK,
            'base_cost' => $baseCost,
            'fees_source' => $fees['source'] ?? null,
            'competitor_price' => $competitorPrice,
            'price_before' => $currentPrice,
            'floor_price' => null,
            'target_price' => null,
            'margin_before' => null,
            'margin_after' => null,
            'deviation' => null,
            'deviation_percent' => null,
        ];
        if ($baseCost === null || $baseCost <= 0) {
            return ['status' => self::NO_COST] + $row;
        }
        if ($fees === null) {
            return ['status' => self::NO_FEES] + $row;
        }
        $channel = ['tax_percent' => $taxPercent] + $fees;
        $floor = MarginCalculator::priceFor($minMarginPercent, $baseCost, $channel);
        if ($floor === null) {
            return ['status' => self::UNREACHABLE] + $row;
        }
        $row['floor_price'] = $floor;
        if ($currentPrice !== null && $currentPrice > 0) {
            $row['margin_before'] = MarginCalculator::margin($currentPrice, $baseCost, $channel);
        }
        if ($competitorPrice === null || $competitorPrice <= 0) {
            return ['status' => self::NO_COMPETITOR] + $row;
        }
        $wanted = round($competitorPrice - $undercut, 2);
        $target = max($wanted, $floor);
        $row['status'] = $wanted < $floor ? self::FLOOR_ABOVE_COMPETITOR : self::OK;
        $row['target_price'] = $target;
        $row['margin_after'] = MarginCalculator::margin($target, $baseCost, $channel);
        if ($currentPrice !== null && $currentPrice > 0) {
            $row['deviation'] = round($target - $currentPrice, 2);
            $row['deviation_percent'] = round(($target - $currentPrice) / $currentPrice * 100, 2);
        }

        return $row;
    }
}
