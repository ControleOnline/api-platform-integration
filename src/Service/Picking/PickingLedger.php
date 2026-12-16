<?php

namespace ControleOnline\Service\Picking;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads and writes the picking ledger (order_product_picking), api-platform-integration#274.
 */
class PickingLedger
{
    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    /**
     * Picked quantity per order item (never below zero).
     *
     * @param list<int> $orderProductIds
     * @return array<int, float>
     */
    public function pickedByOrderProduct(array $orderProductIds): array
    {
        $orderProductIds = array_values(array_unique(array_filter(array_map('intval', $orderProductIds))));
        if ($orderProductIds === []) {
            return [];
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT order_product_id, SUM(quantity) AS picked FROM order_product_picking
              WHERE order_product_id IN (:ids) GROUP BY order_product_id',
            ['ids' => $orderProductIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['order_product_id']] = max(0.0, (float) $row['picked']);
        }

        return $out;
    }

    /**
     * Locks the order items (SELECT … FOR UPDATE) so two operators picking the same product wait for each
     * other instead of both filling the same remaining units. Must run inside a transaction.
     *
     * @param list<int> $orderProductIds
     */
    public function lockOrderProducts(array $orderProductIds): void
    {
        $orderProductIds = array_values(array_unique(array_filter(array_map('intval', $orderProductIds))));
        if ($orderProductIds === []) {
            return;
        }

        $this->connection()->fetchFirstColumn(
            'SELECT id FROM order_product WHERE id IN (:ids) ORDER BY id FOR UPDATE',
            ['ids' => $orderProductIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
    }

    public function hasRequest(string $idempotencyKey): bool
    {
        return (bool) $this->connection()->fetchOne(
            'SELECT 1 FROM order_product_picking WHERE idempotency_key LIKE :key LIMIT 1',
            ['key' => addcslashes($idempotencyKey, '%_\\') . ':%']
        );
    }

    public function record(int $orderId, int $orderProductId, float $quantity, string $idempotencyKey, ?int $actorId, ?string $deviceOrigin): void
    {
        $this->connection()->insert('order_product_picking', [
            'order_id' => $orderId,
            'order_product_id' => $orderProductId,
            'quantity' => $quantity,
            'idempotency_key' => $idempotencyKey . ':' . $orderProductId,
            'actor_id' => $actorId,
            'device_origin' => $deviceOrigin !== null && trim($deviceOrigin) !== '' ? mb_substr(trim($deviceOrigin), 0, 64) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Last time each order item was picked, "Y-m-d H:i:s". */
    public function lastPickedAt(array $orderProductIds): ?string
    {
        $orderProductIds = array_values(array_unique(array_filter(array_map('intval', $orderProductIds))));
        if ($orderProductIds === []) {
            return null;
        }
        $value = $this->connection()->fetchOne(
            'SELECT MAX(created_at) FROM order_product_picking WHERE order_product_id IN (:ids)',
            ['ids' => $orderProductIds],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return $value ? (string) $value : null;
    }

    public function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
