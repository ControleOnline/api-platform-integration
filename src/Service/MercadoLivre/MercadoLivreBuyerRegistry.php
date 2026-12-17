<?php

namespace ControleOnline\Service\MercadoLivre;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which person is which Mercado Livre buyer (buyer.id), kept in extra_data like the other marketplace ids
 * (api-platform-integration#361).
 *
 * Plain SQL because one person may hold more than one buyer id (two accounts, same document), which the upsert of
 * ExtraDataService would overwrite, and because removed people must never be found.
 */
class MercadoLivreBuyerRegistry
{
    public const CONTEXT = 'MercadoLivre';
    public const FIELD = 'buyer_id';
    public const SOURCE = 'mercadolivre';

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /** Id of the active person holding $buyerId (the oldest one), or null. */
    public function find(string $buyerId): ?int
    {
        if (trim($buyerId) === '') {
            return null;
        }
        $id = (int) $this->connection()->fetchOne(
            "SELECT p.id FROM extra_data d
               JOIN extra_fields f ON f.id = d.extra_fields_id AND f.context = ? AND f.field_name = ? AND f.field_type = 'text'
               JOIN people p ON p.id = d.entity_id AND p.deleted = 0
              WHERE d.entity_name = 'People' AND d.data_value = ? ORDER BY p.id LIMIT 1",
            [self::CONTEXT, self::FIELD, trim($buyerId)],
        );

        return $id > 0 ? $id : null;
    }

    /** Adds $buyerId to the person. Returns the id of the new row, or null when the person already had it. */
    public function remember(int $peopleId, string $buyerId): ?int
    {
        $buyerId = trim($buyerId);
        if ($peopleId <= 0 || $buyerId === '') {
            return null;
        }

        return $this->add($peopleId, self::FIELD, $buyerId);
    }

    public function add(int $peopleId, string $field, string $value): ?int
    {
        $connection = $this->connection();
        $fieldId = $this->fieldId($field);
        $known = $connection->fetchOne(
            "SELECT id FROM extra_data WHERE extra_fields_id = ? AND entity_name = 'People' AND entity_id = ? AND data_value = ?",
            [$fieldId, $peopleId, $value],
        );
        if ($known !== false) {
            return null;
        }
        $connection->insert('extra_data', [
            'extra_fields_id' => $fieldId, 'entity_id' => $peopleId, 'entity_name' => 'People', 'data_value' => $value, 'source' => self::SOURCE,
        ]);

        return (int) $connection->lastInsertId();
    }

    /**
     * Runs $fn while holding the lock of this buyer: the orders of one pack arrive together, and two workers would
     * create the same new buyer twice. Goes on without the lock if it cannot be taken.
     */
    public function exclusively(string $buyerId, callable $fn): mixed
    {
        $connection = $this->connection();
        $key = 'ml-buyer:' . substr(sha1($connection->getDatabase() . ':' . $buyerId), 0, 40);
        try {
            $locked = (int) $connection->fetchOne('SELECT GET_LOCK(?, 10)', [$key]) === 1;
        } catch (\Throwable) {
            $locked = false;
        }
        try {
            return $fn();
        } finally {
            if ($locked) {
                try {
                    $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                } catch (\Throwable) {
                }
            }
        }
    }

    private function fieldId(string $field): int
    {
        $connection = $this->connection();
        $find = static fn (): int => (int) $connection->fetchOne(
            "SELECT id FROM extra_fields WHERE context = ? AND field_name = ? AND field_type = 'text'",
            [self::CONTEXT, $field],
        );
        $id = $find();
        if ($id === 0) {
            $connection->executeStatement(
                "INSERT IGNORE INTO extra_fields (field_name, field_type, context, required, field_configs) VALUES (?, 'text', ?, 0, '{}')",
                [$field, self::CONTEXT],
            );
            $id = $find();
        }

        return $id;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
