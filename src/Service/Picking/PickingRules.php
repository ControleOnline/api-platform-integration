<?php

namespace ControleOnline\Service\Picking;

/**
 * Pure rules of the picking (separação) display, api-platform-integration#274: groups the order items of
 * the pending shipments by product + variation, spreads a picked quantity over those items and reads
 * barcodes. No framework, no database: the services feed it plain arrays.
 *
 * A line is one order item still to ship:
 *   {order_id, order_product_id, product_id, variation_id, variation, name, sku, quantity, picked, handling_limit, mode}
 */
final class PickingRules
{
    private const EPSILON = 1e-9;

    /**
     * True when the product's Mercado Livre listing is Full (fulfillment), api-platform-integration#381:
     * the listing's shipping.logistic_type is "fulfillment" or the product carries a Full inventory_id.
     *
     * A Full listing can still produce an agency (xd_drop_off) or Flex (self_service) shipment, which the
     * store does pick: the picking list decides by the shipment, not by this mark
     * (api-platform-integration#475). Kept for stock/listing reports.
     */
    public static function isFullProduct(?string $logisticType, ?string $inventoryId): bool
    {
        if (mb_strtolower(trim((string) $logisticType)) === 'fulfillment') {
            return true;
        }

        return trim((string) $inventoryId) !== '';
    }

    /**
     * Warehouse of a line of a NON-fulfillment shipment (agency, Flex, collection), for the
     * warehouse x display x integration matrix, api-platform-integration#475.
     *
     * Such a shipment leaves from the store, so a fulfillment (Full) out inventory recorded on the item
     * is a stale mark (e.g. the product's default warehouse is Full because its listing is Full) and must
     * not hide the line: it falls back to "warehouse unknown", which the matrix treats as any store
     * warehouse. Any other warehouse is kept as is, so the per-warehouse configuration still applies.
     *
     * @param ?array{id?: ?int, type?: ?string, name?: ?string} $outInventory
     * @param callable(string, string): bool $isFulfillmentInventory (type, name) => is a Full warehouse
     * @return ?array{id?: ?int, type?: ?string, name?: ?string}
     */
    public static function shipmentLineInventory(?array $outInventory, callable $isFulfillmentInventory): ?array
    {
        if ($outInventory === null) {
            return null;
        }
        if ($isFulfillmentInventory((string) ($outInventory['type'] ?? ''), (string) ($outInventory['name'] ?? ''))) {
            return null;
        }

        return $outInventory;
    }

    /** "12:" (whole product) or "12:v:<marketplace variation id>" or "12:t:<hash of the variation text>". */
    public static function groupKey(int $productId, string $variationId = '', string $variation = ''): string
    {
        $variationId = trim($variationId);
        if ($variationId !== '') {
            return $productId . ':v:' . $variationId;
        }
        $variation = trim($variation);

        return $variation !== '' ? $productId . ':t:' . substr(md5(mb_strtolower($variation)), 0, 12) : $productId . ':';
    }

    /** @return array{product_id: int, variation_id: string} */
    public static function parseGroupKey(string $key): array
    {
        $parts = explode(':', trim($key), 3);

        return [
            'product_id' => (int) ($parts[0] ?? 0),
            'variation_id' => ($parts[1] ?? '') === 'v' ? (string) ($parts[2] ?? '') : '',
        ];
    }

    /**
     * Sums the lines per product + variation. Pending groups first (the earliest dispatch limit first),
     * then the completed ones.
     *
     * @param list<array> $lines
     * @return list<array{key: string, product_id: int, variation_id: string, variation: string, name: string, sku: string, total: float, picked: float, remaining: float, complete: bool, orders: int, order_ids: list<int>, modes: array<string, int>, handling_limit: ?string}>
     */
    public static function group(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $key = self::groupKey((int) $line['product_id'], (string) ($line['variation_id'] ?? ''), (string) ($line['variation'] ?? ''));
            $group = $groups[$key] ?? [
                'key' => $key,
                'product_id' => (int) $line['product_id'],
                'variation_id' => (string) ($line['variation_id'] ?? ''),
                'variation' => (string) ($line['variation'] ?? ''),
                'name' => (string) ($line['name'] ?? ''),
                'sku' => (string) ($line['sku'] ?? ''),
                'total' => 0.0,
                'picked' => 0.0,
                'order_ids' => [],
                'modes' => [],
                'handling_limit' => null,
            ];
            $quantity = (float) $line['quantity'];
            $group['total'] += $quantity;
            $group['picked'] += min($quantity, max(0.0, (float) ($line['picked'] ?? 0)));
            $group['order_ids'][(int) $line['order_id']] = (int) $line['order_id'];
            $mode = (string) ($line['mode'] ?? '');
            if ($mode !== '') {
                $group['modes'][$mode] = ($group['modes'][$mode] ?? 0) + 1;
            }
            $limit = self::limitOf($line);
            if ($limit !== null && ($group['handling_limit'] === null || $limit < $group['handling_limit'])) {
                $group['handling_limit'] = $limit;
            }
            $groups[$key] = $group;
        }

        $out = [];
        foreach ($groups as $group) {
            $group['order_ids'] = array_values($group['order_ids']);
            $group['orders'] = count($group['order_ids']);
            $group['remaining'] = max(0.0, $group['total'] - $group['picked']);
            $group['complete'] = $group['remaining'] <= self::EPSILON;
            $out[] = $group;
        }

        usort($out, static function (array $a, array $b): int {
            return [$a['complete'], $a['handling_limit'] ?? '9999', $a['name']] <=> [$b['complete'], $b['handling_limit'] ?? '9999', $b['name']];
        });

        return $out;
    }

    /**
     * Spreads a picked quantity over the lines of one group. A positive quantity fills the items whose
     * dispatch limit comes first and never goes past what is left; a negative one (a correction) takes
     * back from the items filled last. Returns the signed quantity per order item; what did not fit
     * (more than the total, or taking back more than was picked) is simply not returned.
     *
     * @param list<array> $lines
     * @return array<int, float> order_product_id => signed quantity
     */
    public static function allocate(array $lines, float $quantity): array
    {
        if (abs($quantity) <= self::EPSILON) {
            return [];
        }

        usort($lines, static fn (array $a, array $b): int => [self::limitOf($a) ?? '9999', (int) $a['order_id'], (int) $a['order_product_id']]
            <=> [self::limitOf($b) ?? '9999', (int) $b['order_id'], (int) $b['order_product_id']]);
        if ($quantity < 0) {
            $lines = array_reverse($lines);
        }

        $left = abs($quantity);
        $out = [];
        foreach ($lines as $line) {
            if ($left <= self::EPSILON) {
                break;
            }
            $picked = max(0.0, (float) ($line['picked'] ?? 0));
            $room = $quantity > 0 ? max(0.0, (float) $line['quantity'] - $picked) : $picked;
            $take = min($room, $left);
            if ($take <= self::EPSILON) {
                continue;
            }
            $out[(int) $line['order_product_id']] = $quantity > 0 ? $take : -$take;
            $left -= $take;
        }

        return $out;
    }

    /**
     * Stock of one product for the scan lookup (ui-ppc#115): one row per warehouse of the company and the
     * Full (fulfillment) quantity apart, because Full stock is shipped by Mercado Livre, not picked here.
     *
     * @param list<array{inventory_id: int|string, name: string, type: string, available: float|string|null}> $rows
     * @return array{warehouses: list<array{id: int, name: string, available: float}>, own: float, full: ?float}
     */
    public static function stockSummary(array $rows, callable $isFulfillment): array
    {
        $warehouses = [];
        $own = 0.0;
        $full = null;
        foreach ($rows as $row) {
            $available = round((float) ($row['available'] ?? 0), 3);
            $name = trim((string) ($row['name'] ?? ''));
            if ($isFulfillment((string) ($row['type'] ?? ''), $name)) {
                $full = ($full ?? 0.0) + $available;
                continue;
            }
            $warehouses[] = ['id' => (int) ($row['inventory_id'] ?? 0), 'name' => $name, 'available' => $available];
            $own += $available;
        }
        usort($warehouses, static fn (array $a, array $b): int => [$b['available'], $a['name']] <=> [$a['available'], $b['name']]);

        return ['warehouses' => $warehouses, 'own' => round($own, 3), 'full' => $full === null ? null : round($full, 3)];
    }

    /**
     * What a scanner typed, ready to compare: trimmed and, for numeric codes (EAN/UPC/GTIN-14), without
     * the leading zeros Mercado Livre accepts as the same code (a 12-digit UPC equals its 13-digit EAN).
     */
    public static function normalizeBarcode(string $code): string
    {
        $code = strtoupper(trim(preg_replace('/\s+/', '', $code) ?? ''));
        if ($code !== '' && ctype_digit($code)) {
            $code = ltrim($code, '0');
        }

        return $code;
    }

    /** True for a GTIN-like code (8 to 14 digits): long enough never to be a typed quantity. */
    public static function looksLikeBarcode(string $code): bool
    {
        return (bool) preg_match('/^\d{8,14}$/', trim($code));
    }

    /** Internal product label "P<product id>" or "P<product id>-<variation id>". */
    public static function parseInternalCode(string $code): ?array
    {
        if (!preg_match('/^P(\d+)(?:-(\w+))?$/i', trim($code), $match)) {
            return null;
        }

        return ['product_id' => (int) $match[1], 'variation_id' => (string) ($match[2] ?? '')];
    }

    /**
     * GTINs of a Mercado Livre listing read with include_attributes=all: the item's own GTIN attribute
     * (applies to every variation) and each variation's GTIN, with the variation text. A GTIN attribute
     * may carry several codes separated by commas.
     *
     * @return list<array{variation_id: string, variation: string, code: string}>
     */
    public static function mercadoLivreGtins(array $item): array
    {
        $out = [];
        foreach (self::gtinValues($item['attributes'] ?? []) as $code) {
            $out[] = ['variation_id' => '', 'variation' => '', 'code' => $code];
        }

        foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
            if (!is_array($variation) || trim((string) ($variation['id'] ?? '')) === '') {
                continue;
            }
            $label = [];
            foreach (is_array($variation['attribute_combinations'] ?? null) ? $variation['attribute_combinations'] : [] as $combination) {
                $value = trim((string) ($combination['value_name'] ?? ''));
                if ($value !== '') {
                    $name = trim((string) ($combination['name'] ?? $combination['id'] ?? ''));
                    $label[] = $name !== '' ? $name . ': ' . $value : $value;
                }
            }
            foreach (self::gtinValues($variation['attributes'] ?? []) as $code) {
                $out[] = ['variation_id' => (string) $variation['id'], 'variation' => implode(' · ', $label), 'code' => $code];
            }
        }

        $unique = [];
        foreach ($out as $row) {
            $unique[$row['variation_id'] . '|' . $row['code']] = $row;
        }

        return array_values($unique);
    }

    /** @return list<string> */
    private static function gtinValues(mixed $attributes): array
    {
        $codes = [];
        foreach (is_array($attributes) ? $attributes : [] as $attribute) {
            if (!is_array($attribute) || strtoupper((string) ($attribute['id'] ?? '')) !== 'GTIN') {
                continue;
            }
            foreach (explode(',', (string) ($attribute['value_name'] ?? '')) as $raw) {
                $code = self::normalizeBarcode($raw);
                if ($code !== '' && ctype_digit($code)) {
                    $codes[] = $code;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    private static function limitOf(array $line): ?string
    {
        $limit = $line['handling_limit'] ?? null;
        if (is_array($limit)) {
            $limit = $limit['date'] ?? null;
        }
        $limit = trim((string) $limit);

        return $limit !== '' ? $limit : null;
    }
}
