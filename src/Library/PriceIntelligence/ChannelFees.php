<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Selling costs of a channel, only from what the marketplace API returned (api-platform-integration#604, owner rule
 * of 01/01/2027: "lidos da API de cada marketplace, nunca estimados"). Pure.
 *
 * Returns null when the API data is missing: the caller then shows the channel without a calculated price instead of
 * inventing a fee. Shape: source, fee_percent, fixed_fee (when no bands), fixed_fee_bands, shipping_cost, shipping_from.
 * Mercado Livre is read by the fee sync (MercadoLivreFeesService, #251). Shopee (#352) and Amazon (#613) have no fee
 * reader yet, so they stay null until their account is connected and a reader is added here.
 */
final class ChannelFees
{
    public const SOURCE_MERCADO_LIVRE = 'mercadolivre_api';
    private const DEFAULT_LOGISTIC = 'cross_docking';

    /**
     * Fees of a listing that does not exist yet (supplier item): the company's real classic commission and the fixed
     * fee bands and seller shipping of its most used logistic type, all from the last fee sync snapshot.
     *
     * @param array<string, mixed> $snapshot config "mercado-livre-fees"
     */
    public static function mercadoLivre(array $snapshot): ?array
    {
        $commission = $snapshot['commission_by_listing_type']['gold_special']['avg'] ?? null;
        if (!is_numeric($commission) || (float) $commission <= 0) {
            return null;
        }
        $logistic = self::mainLogistic((array) ($snapshot['shipping_by_logistic'] ?? []));
        $shipping = $snapshot['shipping_by_logistic'][$logistic]['avg'] ?? null;
        $bands = (array) ($snapshot['fixed_fee_bands'][$logistic] ?? []);
        if (!is_numeric($shipping) || $bands === []) {
            return null;
        }

        return self::shape((float) $commission, 0.0, $bands, (float) $shipping, $snapshot);
    }

    /**
     * Fees of one existing listing, as returned for it by the API (config "mercado-livre-fees-items").
     *
     * @param array<string, mixed> $item one listing row of the product
     * @param array<string, mixed> $snapshot config "mercado-livre-fees" (fixed fee bands, free shipping threshold)
     */
    public static function mercadoLivreListing(array $item, array $snapshot): ?array
    {
        if (!is_numeric($item['percentage_fee'] ?? null)) {
            return null;
        }
        $shipping = $item['shipping_cost'] ?? null;
        if (!is_numeric($shipping)) {
            // Free shipping without the seller cost read = unknown cost; otherwise the buyer pays the shipping.
            if (!empty($item['free_shipping'])) {
                return null;
            }
            $shipping = 0.0;
        }
        $bands = (array) ($snapshot['fixed_fee_bands'][(string) ($item['logistic_type'] ?? '')] ?? []);

        return self::shape((float) $item['percentage_fee'], (float) ($item['fixed_fee'] ?? 0), $bands, (float) $shipping, $snapshot);
    }

    private static function shape(float $percent, float $fixed, array $bands, float $shipping, array $snapshot): array
    {
        return [
            'source' => self::SOURCE_MERCADO_LIVRE,
            'fee_percent' => round($percent, 2),
            'fixed_fee' => round($fixed, 2),
            'fixed_fee_bands' => array_values($bands),
            'shipping_cost' => round($shipping, 2),
            // The seller pays the shipping only from the free shipping threshold on (0 = always).
            'shipping_from' => is_numeric($snapshot['free_shipping_threshold'] ?? null) ? (float) $snapshot['free_shipping_threshold'] : 0.0,
            'updated_at' => $snapshot['updated_at'] ?? null,
        ];
    }

    /** @param array<string, array{count?: int}> $shippingByLogistic */
    private static function mainLogistic(array $shippingByLogistic): string
    {
        $best = self::DEFAULT_LOGISTIC;
        $count = -1;
        foreach ($shippingByLogistic as $type => $stats) {
            if ($type !== 'self_service' && (int) ($stats['count'] ?? 0) > $count) {
                [$best, $count] = [(string) $type, (int) ($stats['count'] ?? 0)];
            }
        }

        return $best;
    }
}
