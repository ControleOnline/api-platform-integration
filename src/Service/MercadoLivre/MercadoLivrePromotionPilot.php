<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure decision of the promotion pilot inside the single Mercado Livre price routine (api-platform-integration#767):
 * from the same calculation as the minimum (floor = minimum just pushed, never below the known total cost; burn
 * target when the product is in Full burn) and the `promotions` settings of api-platform-products#72, decides one
 * step per product: join an existing Mercado Livre campaign, leave a promotion that went below the floor, or nothing.
 * Nothing here talks to Mercado Livre; MercadoLivrePromotionsApi re-validates and sends.
 *
 * Rules taken from the settings:
 *  - pilot off -> nothing;
 *  - an active promotion priced below the floor is left first (the cost went up): no promotion passes the floor;
 *  - a product already in an active promotion (not expiring within renewBeforeDays) stays; maxSimultaneous caps the
 *    active promotions of the listing;
 *  - only existing campaigns the listing was invited to (DEAL / SELLER_CAMPAIGN, status candidate) are joined;
 *    the manual individual discount is an exception (manualAsException) and is never created by the routine;
 *  - acceptCofunded off skips campaigns where Mercado Livre pays part of the discount;
 *  - deal price = reference - displayedDiscountPct (or the burn target when lower), kept between minDiscountPct and
 *    maxDiscountPct, inside the credible range Mercado Livre gives, and never below the floor.
 *  - raiseListPrice is not applied here: the routine never changes the list price of the listing.
 */
final class MercadoLivrePromotionPilot
{
    private const ACTIVE = ['started', 'pending', 'sync_requested'];
    private const JOINABLE = ['DEAL', 'SELLER_CAMPAIGN'];

    /**
     * @param array<string, mixed> $promotions settings `promotions` (MercadoLivreAutoPricingSettings::resolve)
     * @param list<array<string, mixed>> $entries promotions of the listing (MercadoLivrePromotions::normalizeItemPromotion)
     * @return array<string, mixed>
     */
    public static function plan(array $promotions, array $entries, ?float $floor, ?float $burnTarget, ?float $itemPrice, \DateTimeImmutable $now): array
    {
        if (empty($promotions['pilot'])) {
            return ['action' => 'none', 'reason' => 'pilot_off'];
        }
        if ($floor === null || $floor <= 0) {
            return ['action' => 'none', 'reason' => 'floor_unknown'];
        }

        foreach ($entries as $entry) {
            if (in_array($entry['status'] ?? '', self::ACTIVE, true) && in_array($entry['type'] ?? '', MercadoLivrePromotions::WRITE_TYPES, true)
                && is_numeric($entry['price'] ?? null) && (float) $entry['price'] < $floor - 0.004) {
                return ['action' => 'leave', 'reason' => 'below_floor', 'floor' => $floor, 'promotion_type' => $entry['type'],
                    'promotion_id' => $entry['type'] === 'PRICE_DISCOUNT' ? null : ($entry['id'] ?? null), 'price' => (float) $entry['price']];
            }
        }

        $renewBefore = max(0, (int) ($promotions['renewBeforeDays'] ?? 0));
        $active = array_values(array_filter($entries, static fn (array $e): bool => in_array($e['status'] ?? '', self::ACTIVE, true)));
        $lasting = array_values(array_filter($active, static fn (array $e): bool => !self::expiresWithin($e, $renewBefore, $now)));
        if ($lasting !== []) {
            return ['action' => 'none', 'reason' => 'already_in_promotion', 'active' => count($active)];
        }
        if (count($active) >= max(1, (int) ($promotions['maxSimultaneous'] ?? 1))) {
            return ['action' => 'none', 'reason' => 'max_simultaneous', 'active' => count($active)];
        }

        $skipped = [];
        foreach (self::candidates($entries, !empty($promotions['acceptCofunded'])) as $candidate) {
            $price = self::dealPrice($promotions, $candidate, $floor, $burnTarget, $itemPrice);
            if ($price === null) {
                $skipped[] = ($candidate['id'] ?? '?') . ':floor_blocks_discount';
                continue;
            }

            return ['action' => 'join', 'reason' => $active !== [] ? 'renew' : 'join_existing_campaign', 'floor' => $floor,
                'request' => ['promotion_type' => $candidate['type'], 'promotion_id' => $candidate['id'], 'deal_price' => $price],
                'reference_price' => $candidate['original_price'] ?? $itemPrice];
        }

        return ['action' => 'none', 'reason' => $skipped !== [] ? 'floor_blocks_discount' : 'no_campaign', 'floor' => $floor, 'skipped' => $skipped];
    }

    /**
     * Price to offer in one campaign, or null when the floor leaves no valid discount.
     *
     * @param array<string, mixed> $promotions
     * @param array<string, mixed> $candidate
     */
    public static function dealPrice(array $promotions, array $candidate, float $floor, ?float $burnTarget, ?float $itemPrice): ?float
    {
        $reference = is_numeric($candidate['original_price'] ?? null) ? (float) $candidate['original_price'] : $itemPrice;
        if ($reference === null || $reference <= 0) {
            return null;
        }
        $minPct = max(MercadoLivrePromotions::MIN_DISCOUNT_PERCENT, (float) ($promotions['minDiscountPct'] ?? 0));
        $maxPct = min(MercadoLivrePromotions::MAX_DISCOUNT_PERCENT - 0.01, (float) ($promotions['maxDiscountPct'] ?? $minPct));
        if ($maxPct < $minPct) {
            return null;
        }
        $desired = $reference * (1 - max(0.0, (float) ($promotions['displayedDiscountPct'] ?? $minPct)) / 100);
        if ($burnTarget !== null && $burnTarget > 0 && $burnTarget < $desired) {
            $desired = $burnTarget;
        }
        $low = max($floor, $reference * (1 - $maxPct / 100));
        $high = $reference * (1 - $minPct / 100);
        if (is_numeric($candidate['min_discounted_price'] ?? null)) {
            $low = max($low, (float) $candidate['min_discounted_price']);
        }
        if (is_numeric($candidate['max_discounted_price'] ?? null)) {
            $high = min($high, (float) $candidate['max_discounted_price']);
        }
        $low = ceil(round($low * 100, 6)) / 100;
        $high = floor(round($high * 100, 6)) / 100;
        if ($low > $high) {
            return null;
        }

        return round(min($high, max($low, $desired)), 2);
    }

    /** @param list<array<string, mixed>> $entries @return list<array<string, mixed>> best first (highest credible price) */
    private static function candidates(array $entries, bool $acceptCofunded): array
    {
        $out = array_values(array_filter($entries, static fn (array $e): bool => ($e['status'] ?? '') === 'candidate'
            && in_array($e['type'] ?? '', self::JOINABLE, true) && is_string($e['id'] ?? null)
            && ($acceptCofunded || !is_numeric($e['meli_percentage'] ?? null) || (float) $e['meli_percentage'] <= 0)));
        usort($out, static fn (array $a, array $b): int => (float) ($b['max_discounted_price'] ?? 0) <=> (float) ($a['max_discounted_price'] ?? 0));

        return $out;
    }

    private static function expiresWithin(array $entry, int $days, \DateTimeImmutable $now): bool
    {
        if (!is_string($entry['finish_date'] ?? null)) {
            return false;
        }
        try {
            $finish = new \DateTimeImmutable($entry['finish_date']);
        } catch (\Throwable) {
            return false;
        }

        return $finish <= $now->modify('+' . $days . ' days');
    }
}
