<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * Consolidation of the processed webhooks in the central database (table webhook_consolidation).
 * It is the record that an event was processed (idempotence key: provider + event id) and can be
 * deleted later by the admin maintenance cron.
 */
interface ConsolidationStore
{
    public const DONE = 'done';
    public const DEAD = 'dead';

    public function has(string $provider, string $id): bool;

    /** Idempotent: a second call for the same provider+id is a no-op. $payload only for dead events. */
    public function record(string $provider, string $id, string $status, int $httpStatus, int $attempts, \DateTimeImmutable $receivedAt, ?string $error, ?string $payload, \DateTimeImmutable $now): void;

    /**
     * Dead rows to replay, oldest first.
     * @return list<array{provider: string, id: string, attempts: int, receivedAt: ?string, payload: ?string}>
     */
    public function dead(?string $provider, ?\DateTimeImmutable $receivedSince, int $limit): array;

    /** Outcome of replaying a dead row: DONE clears the payload; DEAD keeps it with the new status/error. */
    public function resolveDead(string $provider, string $id, string $status, int $httpStatus, int $attempts, ?string $error, \DateTimeImmutable $now): void;

    /** Deletes done rows older than $doneBefore and dead rows older than $deadBefore. Returns rows deleted. */
    public function purge(\DateTimeImmutable $doneBefore, \DateTimeImmutable $deadBefore, int $limit): int;
}
