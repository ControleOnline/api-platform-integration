<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * Queue of received webhooks (Firestore webhooks/{provider}/events/{id}), read by the worker.
 * The queue is always emptied: an event leaves it when processed (consolidation row written first)
 * or when it ran out of attempts (moved to the central database as dead).
 */
interface WebhookQueue
{
    /** @return list<array<string, mixed>> documents with 'provider' and 'id' added */
    public function pending(int $limit): array;

    /** Removes the event from the queue. Idempotent: a missing event is not an error. */
    public function delete(string $provider, string $id): void;

    /** Registers a failed attempt (the event stays queued for the next run). */
    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void;
}
