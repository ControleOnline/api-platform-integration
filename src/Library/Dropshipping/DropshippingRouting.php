<?php

namespace ControleOnline\Library\Dropshipping;

/**
 * Pure rules of the dropshipping stock (api-platform-integration#533). Supplier stock is a warehouse of its own:
 * never summed with own stock, never Full, never moved by a sale, never picked here.
 */
final class DropshippingRouting
{
    public const TYPE = 'dropshipping';
    /** order.otherInformations key with the supplier responsible for the sale. */
    public const ORDER_KEY = 'dropshipping';

    public static function isDropshippingInventory(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::TYPE;
    }

    /**
     * Where a product sold on a marketplace ships from, given its stock rows (one per warehouse).
     * It is dropshipping only when EVERY warehouse that holds it is a supplier warehouse (the product has no own
     * and no Full stock row): a product that is also in own stock keeps the normal flow.
     *
     * @param list<array{inventory_id: int, type: string, supplier_id: int|null}> $rows
     * @return ?array{inventory_id: int, supplier_id: int} null = not a dropshipping sale
     */
    public static function source(array $rows): ?array
    {
        $supplier = null;
        foreach ($rows as $row) {
            if (!self::isDropshippingInventory($row['type'] ?? null)) {
                return null;
            }
            if ($supplier === null && (int) ($row['supplier_id'] ?? 0) > 0) {
                $supplier = ['inventory_id' => (int) $row['inventory_id'], 'supplier_id' => (int) $row['supplier_id']];
            }
        }

        return $supplier;
    }

    /**
     * Stock sync plan: the supplier quantity of each linked product, written ONLY to the supplier warehouse.
     *
     * @param array<string, SupplierStockItem> $stock by supplier SKU
     * @param array<string, int> $productBySku supplier SKU => our product id
     * @return list<array{product_id: int, sku: string, available: float, cost: ?float, lead_time_days: ?int}>
     */
    public static function plan(array $stock, array $productBySku): array
    {
        $plan = [];
        foreach ($productBySku as $sku => $productId) {
            $item = $stock[$sku] ?? null;
            // A SKU the supplier no longer lists is out of stock there, not "unknown".
            $plan[] = [
                'product_id' => (int) $productId,
                'sku' => (string) $sku,
                'available' => $item?->quantity ?? 0.0,
                'cost' => $item?->cost,
                'lead_time_days' => $item?->leadTimeDays,
            ];
        }

        return $plan;
    }
}
