<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

/**
 * Which warehouse feeds a marketplace channel (Shopee, Amazon). Only own warehouses (type "sales") are selectable:
 * the Mercado Livre Full warehouse ("fulfillment") and any other kind never feed another channel.
 */
final class ChannelStockChoice
{
    public const OWN_TYPE = 'sales';

    /**
     * @param list<array{id: int|string, inventory?: ?string, type?: ?string}> $rows inventories of the company
     * @return list<array{id: int, name: string}>
     */
    public static function selectable(array $rows): array
    {
        $options = [];
        foreach ($rows as $row) {
            if (($row['type'] ?? null) !== self::OWN_TYPE) {
                continue;
            }
            $options[] = ['id' => (int) $row['id'], 'name' => trim((string) ($row['inventory'] ?? '')) ?: ('#' . (int) $row['id'])];
        }

        return $options;
    }

    /** @param list<array{id: int, name: string}> $options */
    public static function isAllowed(array $options, int $inventoryId): bool
    {
        foreach ($options as $option) {
            if ($option['id'] === $inventoryId) {
                return true;
            }
        }

        return false;
    }
}
