<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Full stock reconciliation (api-platform-integration#694). No requests, no database.
 *
 * Units enter and leave the Mercado Livre warehouses without any ERP event (inbound shipments, transfers,
 * withdrawals, losses, adjustments); the ERP only saw the sales, so its Full balance drifted (prod 29/12: -4 in the
 * ERP, 4 in ML after two inbounds of 1 and 7). Mercado Livre is the only source of the Full stock, so the Full
 * warehouse follows the available quantity ML reports.
 */
final class MercadoLivreFullStockRules
{
    /** @return list<string> Full inventory ids of a listing (one per variation when it has variations). */
    public static function inventoryIds(array $item): array
    {
        $ids = [];
        foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
            if (is_array($variation) && !empty($variation['inventory_id'])) {
                $ids[] = (string) $variation['inventory_id'];
            }
        }
        if ($ids === [] && !empty($item['inventory_id'])) {
            $ids[] = (string) $item['inventory_id'];
        }

        return array_values(array_unique($ids));
    }

    /** Available units of a GET /inventories/{id}/stock/fulfillment answer, null when it is not one. */
    public static function availableOf(mixed $stock): ?int
    {
        if (!is_array($stock) || !isset($stock['available_quantity']) || !is_numeric($stock['available_quantity'])) {
            return null;
        }

        return max(0, (int) $stock['available_quantity']);
    }

    /**
     * Units in Full of each product: the sum of its inventory ids (each one counted once per product). A product
     * with an inventory id that could not be read is left out (null), never written as zero.
     *
     * @param array<int, list<string>> $inventoryIdsByProduct
     * @param array<string, ?int> $availableByInventory
     * @return array<int, int>
     */
    public static function quantities(array $inventoryIdsByProduct, array $availableByInventory): array
    {
        $out = [];
        foreach ($inventoryIdsByProduct as $productId => $inventoryIds) {
            $inventoryIds = array_values(array_unique($inventoryIds));
            if ($inventoryIds === []) {
                continue;
            }
            $sum = 0;
            foreach ($inventoryIds as $inventoryId) {
                $available = $availableByInventory[$inventoryId] ?? null;
                if ($available === null) {
                    continue 2;
                }
                $sum += $available;
            }
            $out[(int) $productId] = $sum;
        }

        return $out;
    }

    /**
     * What to write in the ERP Full warehouse: the products whose ERP balance differs from ML. A product sold in
     * Full a few minutes ago is skipped: ML confirms the sale (SALE_CONFIRMATION) some minutes after the order,
     * so its number may not have the sale yet while the ERP already took it out; the next run settles it.
     * Products without an ERP row are written only when ML has units.
     *
     * @param array<int, float> $erp ERP available in the Full warehouse by product
     * @param array<int, int> $ml ML available in Full by product
     * @param list<int> $recentlySold products with a Full sale in the last minutes
     * @return list<array{product_id: int, erp: ?float, ml: int}>
     */
    public static function adjustments(array $erp, array $ml, array $recentlySold): array
    {
        $recent = array_flip(array_map('intval', $recentlySold));
        $changes = [];
        foreach ($ml as $productId => $quantity) {
            $productId = (int) $productId;
            if (isset($recent[$productId])) {
                continue;
            }
            $current = array_key_exists($productId, $erp) ? (float) $erp[$productId] : null;
            if ($current === null ? $quantity <= 0 : abs($current - $quantity) < 0.0001) {
                continue;
            }
            $changes[] = ['product_id' => $productId, 'erp' => $current, 'ml' => (int) $quantity];
        }

        return $changes;
    }

    /** The hourly run is due (never ran, or the last run is older than the interval). */
    public static function isDue(?string $lastRunAt, int $intervalSeconds, int $now): bool
    {
        $last = strtotime((string) $lastRunAt);

        return $last === false || $now - $last >= $intervalSeconds;
    }
}
