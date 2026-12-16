<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the purchase cost import (api-platform-integration#280): matching a listing bought on Mercado Livre
 * to the listing of an ERP product, and the unit cost of a purchase line.
 */
final class MercadoLivrePurchaseMatcher
{
    /** Title similarity from which a match goes to the review list (never applied automatically). */
    public const REVIEW_SCORE = 0.5;

    /** GTIN/EAN values of an item body (attributes GTIN/EAN, also inside variations). @return list<string> */
    public static function gtins(array $item): array
    {
        $out = [];
        $lists = [(array) ($item['attributes'] ?? [])];
        foreach ((array) ($item['variations'] ?? []) as $variation) {
            if (is_array($variation)) {
                $lists[] = (array) ($variation['attributes'] ?? []);
                $lists[] = (array) ($variation['attribute_combinations'] ?? []);
            }
        }
        foreach ($lists as $attributes) {
            foreach ($attributes as $attribute) {
                if (!is_array($attribute) || !in_array(strtoupper((string) ($attribute['id'] ?? '')), ['GTIN', 'EAN', 'UPC'], true)) {
                    continue;
                }
                foreach (preg_split('/[\s,;\/]+/', (string) ($attribute['value_name'] ?? '')) ?: [] as $value) {
                    $digits = preg_replace('/\D/', '', $value);
                    if (strlen($digits) >= 8) {
                        $out[ltrim($digits, '0')] = true;
                    }
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** Normalized words of a title (no accents, lower case, 2+ chars). @return list<string> */
    public static function words(string $title): array
    {
        $title = mb_strtolower($title);
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
        $title = $ascii !== false ? $ascii : $title;
        $words = preg_split('/[^a-z0-9]+/', $title) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $w): bool => strlen($w) >= 2)));
    }

    public static function titleScore(string $a, string $b): float
    {
        $wa = self::words($a);
        $wb = self::words($b);
        if ($wa === [] || $wb === []) {
            return 0.0;
        }
        $common = count(array_intersect($wa, $wb));

        return round($common / count(array_unique(array_merge($wa, $wb))), 3);
    }

    /**
     * Match of a bought item against one ERP listing.
     *
     * @return array{score: float, by: string, auto: bool}
     */
    public static function match(array $bought, array $own): array
    {
        $catalogA = trim((string) ($bought['catalog_product_id'] ?? ''));
        $catalogB = trim((string) ($own['catalog_product_id'] ?? ''));
        if ($catalogA !== '' && $catalogA === $catalogB) {
            return ['score' => 1.0, 'by' => 'catalog', 'auto' => true];
        }
        $gtinA = self::gtins($bought);
        if ($gtinA !== [] && array_intersect($gtinA, self::gtins($own)) !== []) {
            return ['score' => 1.0, 'by' => 'gtin', 'auto' => true];
        }
        $score = self::titleScore((string) ($bought['title'] ?? ''), (string) ($own['title'] ?? ''));

        return ['score' => $score, 'by' => 'title', 'auto' => false];
    }

    /**
     * Unit cost of a purchase line: (unit price × quantity + shipping share) / quantity, the shipping of the order
     * split by the value of each line.
     *
     * @param list<array{unit_price: float, quantity: float}> $lines all lines of the order
     */
    public static function unitCost(float $unitPrice, float $quantity, float $orderShipping, array $lines): ?float
    {
        if ($quantity <= 0 || $unitPrice < 0) {
            return null;
        }
        $total = 0.0;
        foreach ($lines as $line) {
            $total += max(0.0, (float) $line['unit_price']) * max(0.0, (float) $line['quantity']);
        }
        $value = $unitPrice * $quantity;
        $share = $total > 0 ? max(0.0, $orderShipping) * $value / $total : 0.0;

        return round(($value + $share) / $quantity, 4);
    }
}
