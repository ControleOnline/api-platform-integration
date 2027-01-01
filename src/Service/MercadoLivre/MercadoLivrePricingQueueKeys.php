<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\RealtimeFirebase\RealtimeFirebaseKeys;

/**
 * Paths and payload rules of the Mercado Livre price processing queue in the Firebase Realtime Database
 * (api-platform-integration#664). One child per stock (product_inventory id) under the tenant and company, so the
 * same stock queued twice before the worker runs is processed once. Pure: unit tested without Firebase.
 */
final class MercadoLivrePricingQueueKeys
{
    /** Root outside "tenants/": devices never read it, only the service account of the API writes and reads it. */
    public const ROOT = 'processing/mercadolivre/pricing';

    public static function tenantPath(string $tenantKey): string
    {
        return self::ROOT . '/' . $tenantKey;
    }

    public static function companyPath(string $tenantKey, int $companyId): string
    {
        return self::tenantPath($tenantKey) . '/' . $companyId;
    }

    /**
     * Multi-location update that queues the given stocks (relative to the database root).
     *
     * @param list<int> $productInventoryIds
     * @return array<string, array<string, mixed>>
     */
    public static function enqueueChildren(string $tenantKey, int $companyId, array $productInventoryIds, string $reason): array
    {
        $children = [];
        foreach (self::ids($productInventoryIds) as $id) {
            $children[self::companyPath($tenantKey, $companyId) . '/' . $id] = [
                'reason' => $reason,
                'queuedAt' => ['.sv' => 'timestamp'],
            ];
        }

        return $children;
    }

    /**
     * Multi-location update that removes the processed stocks. The worker reads the ERP range of each stock after
     * reading the queue, so a stock queued again while it ran was already processed with the new range (only a
     * change in the few milliseconds between its push and this removal waits for the next trigger).
     *
     * @param list<int> $productInventoryIds
     * @return array<string, null>
     */
    public static function ackChildren(string $tenantKey, int $companyId, array $productInventoryIds): array
    {
        $children = [];
        foreach (self::ids($productInventoryIds) as $id) {
            $children[self::companyPath($tenantKey, $companyId) . '/' . $id] = null;
        }

        return $children;
    }

    /**
     * Pending stocks per company from the GET of the tenant node: {companyId: {piId: {...}}}.
     *
     * @return array<int, list<int>> company id => stock ids (ascending)
     */
    public static function parsePending(mixed $tenantNode): array
    {
        $pending = [];
        if (!is_array($tenantNode)) {
            return $pending;
        }
        foreach ($tenantNode as $companyId => $stocks) {
            if (!is_numeric($companyId) || (int) $companyId <= 0 || !is_array($stocks)) {
                continue;
            }
            $ids = self::ids(array_keys($stocks));
            if ($ids !== []) {
                $pending[(int) $companyId] = $ids;
            }
        }
        ksort($pending);

        return $pending;
    }

    public static function tenantKey(string $databaseName): string
    {
        return RealtimeFirebaseKeys::encode($databaseName);
    }

    /** @return list<int> positive, unique, ascending */
    private static function ids(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[(int) $value] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }
}
