<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * webhook_consolidation in the central database (the default connection; handlers that switch to a
 * tenant database are switched back by the consumer before it writes here).
 * Not an entity: it is an operational log, created on first use (CREATE TABLE IF NOT EXISTS).
 */
final class DbalConsolidationStore implements ConsolidationStore
{
    private bool $ready = false;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function has(string $provider, string $id): bool
    {
        $this->ensureTable();

        return (bool) $this->connection()->fetchOne('SELECT 1 FROM webhook_consolidation WHERE provider = ? AND event_id = ?', [$provider, $id]);
    }

    public function record(string $provider, string $id, string $status, int $httpStatus, int $attempts, \DateTimeImmutable $receivedAt, ?string $error, ?string $payload, \DateTimeImmutable $now): void
    {
        $this->ensureTable();
        try {
            $this->connection()->insert('webhook_consolidation', [
                'provider' => $provider,
                'event_id' => $id,
                'status' => $status,
                'http_status' => $httpStatus,
                'attempts' => $attempts,
                'received_at' => $receivedAt->format('Y-m-d H:i:s'),
                'processed_at' => $now->format('Y-m-d H:i:s'),
                'error' => $error !== null ? mb_substr($error, 0, 1000) : null,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            // already consolidated by a previous (interrupted) run
        }
    }

    public function dead(?string $provider, ?\DateTimeImmutable $receivedSince, int $limit): array
    {
        $this->ensureTable();
        $sql = 'SELECT provider, event_id, attempts, received_at, payload FROM webhook_consolidation WHERE status = ?';
        $params = [self::DEAD];
        if ($provider !== null) {
            $sql .= ' AND provider = ?';
            $params[] = $provider;
        }
        if ($receivedSince !== null) {
            $sql .= ' AND received_at >= ?';
            $params[] = $receivedSince->format('Y-m-d H:i:s');
        }
        $rows = $this->connection()->fetchAllAssociative($sql . ' ORDER BY received_at, id LIMIT ' . max(1, $limit), $params);

        return array_map(static fn (array $r): array => [
            'provider' => (string) $r['provider'],
            'id' => (string) $r['event_id'],
            'attempts' => (int) $r['attempts'],
            'receivedAt' => $r['received_at'] !== null ? (string) $r['received_at'] : null,
            'payload' => $r['payload'] !== null ? (string) $r['payload'] : null,
        ], $rows);
    }

    public function resolveDead(string $provider, string $id, string $status, int $httpStatus, int $attempts, ?string $error, \DateTimeImmutable $now): void
    {
        $this->ensureTable();
        $values = ['status' => $status, 'http_status' => $httpStatus, 'attempts' => $attempts, 'processed_at' => $now->format('Y-m-d H:i:s'),
            'error' => $error !== null ? mb_substr($error, 0, 1000) : null];
        if ($status === self::DONE) {
            $values['payload'] = null;
        }
        $this->connection()->update('webhook_consolidation', $values, ['provider' => $provider, 'event_id' => $id, 'status' => self::DEAD]);
    }

    public function purge(\DateTimeImmutable $doneBefore, \DateTimeImmutable $deadBefore, int $limit): int
    {
        $this->ensureTable();
        $deleted = 0;
        foreach ([[self::DONE, $doneBefore], [self::DEAD, $deadBefore]] as [$status, $before]) {
            $ids = $this->connection()->fetchFirstColumn(
                'SELECT id FROM webhook_consolidation WHERE status = ? AND processed_at < ? ORDER BY id LIMIT ' . max(1, $limit),
                [$status, $before->format('Y-m-d H:i:s')],
            );
            foreach (array_chunk($ids, 500) as $chunk) {
                $deleted += (int) $this->connection()->executeStatement(
                    'DELETE FROM webhook_consolidation WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                    array_map('intval', $chunk),
                );
            }
        }

        return $deleted;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function ensureTable(): void
    {
        if ($this->ready) {
            return;
        }
        $sqlite = str_contains(strtolower($this->connection()->getDatabasePlatform()::class), 'sqlite');
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $text = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
        $this->connection()->executeStatement("CREATE TABLE IF NOT EXISTS webhook_consolidation (
            id $id,
            provider VARCHAR(32) NOT NULL,
            event_id CHAR(64) NOT NULL,
            status VARCHAR(8) NOT NULL,
            http_status INT NOT NULL DEFAULT 0,
            attempts INT NOT NULL DEFAULT 1,
            received_at DATETIME NULL,
            processed_at DATETIME NOT NULL,
            error VARCHAR(1000) NULL,
            payload $text NULL,
            UNIQUE (provider, event_id)" . ($sqlite ? '' : ',
            INDEX webhook_consolidation_processed (status, processed_at)') . '
        )');
        if ($sqlite) {
            $this->connection()->executeStatement('CREATE INDEX IF NOT EXISTS webhook_consolidation_processed ON webhook_consolidation (status, processed_at)');
        }
        $this->ready = true;
    }
}
