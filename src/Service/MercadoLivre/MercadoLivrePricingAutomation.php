<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre pricing automation (api-platform-integration#167), from the official doc
 * "Automatizações de preços": GET/POST/PUT /pricing-automation/items/{item}/automation with
 * {rule_id, min_price, max_price}; rules from GET /pricing-automation/items/{item}/rules (INT, INT_EXT).
 */
final class MercadoLivrePricingAutomation
{
    /** "Preço para ganhar no Mercado Livre" is the one also accepted for catalog items. */
    public const PREFERRED_RULES = ['INT', 'INT_EXT'];

    public static function pickRule(?array $rulesResponse): ?string
    {
        $available = [];
        foreach ((array) ($rulesResponse['rules'] ?? []) as $rule) {
            $id = strtoupper(trim((string) (is_array($rule) ? ($rule['rule_id'] ?? '') : $rule)));
            if ($id !== '') {
                $available[] = $id;
            }
        }
        foreach (self::PREFERRED_RULES as $rule) {
            if (in_array($rule, $available, true)) {
                return $rule;
            }
        }

        return $available[0] ?? null;
    }

    public static function currentRule(?array $automation): ?string
    {
        $rule = strtoupper(trim((string) ($automation['item_rule']['rule_id'] ?? '')));

        return $rule !== '' ? $rule : null;
    }

    /** @return array{rule_id: string, min_price: float, max_price: float}|null */
    public static function payload(?string $rule, ?float $minimum, ?float $maximum): ?array
    {
        if ($rule === null || $minimum === null || $minimum <= 0) {
            return null;
        }
        $maximum = $maximum !== null && $maximum >= $minimum ? $maximum : $minimum;

        return ['rule_id' => $rule, 'min_price' => round($minimum, 2), 'max_price' => round($maximum, 2)];
    }

    /**
     * Price floor (api-platform-products#48): the minimum sent never goes below the current listing price; the
     * maximum stays >= the minimum.
     *
     * @return array{0: float, 1: float}
     */
    public static function floorRange(float $minimum, float $maximum, ?float $currentPrice): array
    {
        if ($currentPrice !== null && $currentPrice > 0) {
            $minimum = max($minimum, round($currentPrice, 2));
        }

        $minimum = round($minimum, 2);

        // Mercado Livre refuses max_price <= min_price: the maximum stays at least one cent above.
        return [$minimum, round(max($maximum, $minimum + 0.01), 2)];
    }

    /**
     * Correction target of a listing without automation, from the price snapshot: the price goes back to the
     * highest of the minimum and the snapshot price, only when it is above that now. Never below the snapshot.
     */
    public static function correctionTarget(float $livePrice, float $minimum, ?float $snapshotPrice): ?float
    {
        if ($snapshotPrice === null || $snapshotPrice <= 0) {
            return null;
        }
        $target = round(max($minimum, $snapshotPrice), 2);

        return round($livePrice, 2) > $target ? $target : null;
    }

    /**
     * Safe relink of a closed listing: exactly one active or paused candidate, with the same SKU or user product
     * as the closed listing, and not linked to another ERP product.
     *
     * @param array<string, mixed> $closed item body (seller_custom_field, attributes, user_product_id)
     * @param list<array<string, mixed>> $candidates item bodies
     * @param list<string> $linkedIds item ids already linked to some ERP product
     */
    public static function relinkTarget(array $closed, array $candidates, array $linkedIds): ?string
    {
        $sku = self::itemSku($closed);
        $up = trim((string) ($closed['user_product_id'] ?? ''));
        $matches = [];
        foreach ($candidates as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || $id === (string) ($closed['id'] ?? '') || !in_array($item['status'] ?? '', ['active', 'paused'], true)) {
                continue;
            }
            $sameUp = $up !== '' && $up === trim((string) ($item['user_product_id'] ?? ''));
            $sameSku = $sku !== '' && $sku === self::itemSku($item);
            if (($sameUp || $sameSku) && !in_array($id, $linkedIds, true)) {
                $matches[$id] = true;
            }
        }

        return count($matches) === 1 ? (string) array_key_first($matches) : null;
    }

    /** SELLER_SKU attribute, else seller_custom_field. */
    public static function itemSku(array $item): string
    {
        foreach ((array) ($item['attributes'] ?? []) as $attribute) {
            if (is_array($attribute) && ($attribute['id'] ?? '') === 'SELLER_SKU' && trim((string) ($attribute['value_name'] ?? '')) !== '') {
                return trim((string) $attribute['value_name']);
            }
        }

        return trim((string) ($item['seller_custom_field'] ?? ''));
    }

    /**
     * PUT /items body for a new price: one entry per variation when the listing has variations.
     *
     * @param list<array<string, mixed>> $variations
     */
    public static function pricePayload(array $variations, float $price): array
    {
        $ids = [];
        foreach ($variations as $variation) {
            if (is_array($variation) && isset($variation['id']) && $variation['id'] !== '') {
                $ids[] = ['id' => $variation['id'], 'price' => round($price, 2)];
            }
        }

        return $ids === [] ? ['price' => round($price, 2)] : ['variations' => $ids];
    }

    /** True when the listing has been above its minimum for longer than $hours. */
    public static function fixDue(int $since, int $now, float $hours): bool
    {
        return $hours > 0 && ($now - $since) >= $hours * 3600;
    }

    /**
     * True when the ERP range of a stock comes from a real cost (purchase invoice/order, supplier, real CSV). An
     * estimated or unknown cost (cost_source empty or "estimated…", or the snapshot floor of api-platform-products#48
     * still active) never sets a price on Mercado Livre anymore (api-platform-integration#664): the listing keeps
     * its price and is flagged to reconcile the real cost.
     */
    public static function hasRealCost(?string $costSource, bool $floorActive): bool
    {
        $costSource = strtolower(trim((string) $costSource));

        return !$floorActive && $costSource !== '' && $costSource !== 'null' && !str_starts_with($costSource, 'estimated');
    }

    /** Raise-only rule for listings without automation: true only when the minimum is above the current price. */
    public static function shouldRaise(float $currentPrice, float $minimum): bool
    {
        return $currentPrice > 0 && round($minimum, 2) > round($currentPrice, 2);
    }

    /** The stored range already matches the remote automation: nothing to send. */
    public static function isInSync(?array $automation, float $minimum, float $maximum): bool
    {
        if (!is_array($automation) || self::currentRule($automation) === null) {
            return false;
        }

        return abs((float) ($automation['min_price'] ?? -1) - $minimum) < 0.005
            && abs((float) ($automation['max_price'] ?? -1) - $maximum) < 0.005;
    }

    /**
     * Quantity the Mercado Livre replenishment planning suggests for the Full ("Planejamento de reposição para
     * Fulfilment"): exact → value, range → max, no replenishment → 0, unknown → null.
     */
    public static function suggestedQuantity(?array $result): ?int
    {
        $recommendation = is_array($result['recommendation'] ?? null) ? $result['recommendation'] : null;
        if ($recommendation === null) {
            return null;
        }
        $type = strtoupper((string) ($recommendation['recommendation_type'] ?? ''));
        if ($type !== '' && $type !== 'REPLENISH') {
            return 0;
        }
        $quantity = is_array($recommendation['suggested_quantity'] ?? null) ? $recommendation['suggested_quantity'] : null;
        if ($quantity === null) {
            return $type === 'REPLENISH' ? null : 0;
        }
        $value = strtolower((string) ($quantity['type'] ?? 'exact')) === 'range'
            ? ($quantity['max'] ?? $quantity['value'] ?? null)
            : ($quantity['value'] ?? null);

        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
