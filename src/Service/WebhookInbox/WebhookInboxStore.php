<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

/**
 * Transient inbox of received webhooks, one store per integration (api-platform-integration#486).
 *
 * Retention (Kim, 23/12): nothing is deleted on read nor on consolidation. Consolidating only sets
 * expireAt; the admin maintenance cron deletes what is past expireAt (purgeExpired).
 */
interface WebhookInboxStore
{
    /**
     * Stores the event. Returns its id; a redelivery of an identical event returns the same id
     * without creating a second document.
     *
     * @throws WebhookInboxException when the event could not be durably stored
     */
    public function store(WebhookEvent $event): string;

    /** @return list<array<string, mixed>> pending documents (each with 'id'), oldest first */
    public function pending(string $integration, int $limit): array;

    /** Marks the event consolidated and schedules its deletion. Returns false when it does not exist. */
    public function consolidate(string $integration, string $id, \DateTimeImmutable $expireAt): bool;

    /** Records a failed replay; after $maxAttempts the event becomes 'dead' (kept, never auto-deleted). */
    public function recordFailure(string $integration, string $id, int $status, string $error, int $maxAttempts): bool;

    /** Deletes consolidated events whose expireAt is in the past. Returns how many were deleted. */
    public function purgeExpired(string $integration, \DateTimeImmutable $now, int $limit): int;
}
