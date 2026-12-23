<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Where the Mercado Livre notifications live: the `integration` table (queue WebhookCapture), processed by Symfony Messenger.
 * There is no table of its own (rule agents-brain-community#605).
 */
interface MercadoLivreNotificationStore
{
    /**
     * @param array{topics?: list<string>, status?: string, attention?: bool, since?: string} $filters status: queued|processing|processed|error|pending (not processed)
     * @return list<array{id: int, retry: int, created_at: string, status: string, real_status: string, body: string, headers: ?string}>
     */
    public function search(string $sellerId, array $filters, int $limit, int $offset): array;

    /** @return array<string, array<string, int>> topic => [queued|processing|processed|error => count] */
    public function countByTopic(string $sellerId, string $since): array;

    /** @return array{id: int, retry: int, created_at: string, status: string, real_status: string, body: string, headers: ?string}|null */
    public function find(string $sellerId, int $id): ?array;

    /** Puts a failed event (status error) back in the queue and dispatches it; false when it is not in error. */
    public function reopen(string $sellerId, int $id): bool;

    /**
     * Stores a notification received outside the webhook (missed_feeds) through the same capture as the webhook,
     * so the same idempotency applies.
     *
     * @param array<string, mixed> $payload
     * @return array{id: ?int, duplicate: bool}
     */
    public function ingest(array $payload): array;

    /** Deletes processed events older than $processedBefore and events kept for the feed/errors older than $keptBefore. */
    public function cleanup(\DateTimeInterface $processedBefore, \DateTimeInterface $keptBefore): int;
}
