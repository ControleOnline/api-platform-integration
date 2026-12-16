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

        return [round($minimum, 2), round(max($maximum, $minimum), 2)];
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
