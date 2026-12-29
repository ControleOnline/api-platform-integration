<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * The batch sent by the separate worker (api-community#1086) seen as a WebhookQueue, so the API runs
 * the very same WebhookConsumer as webhooks:consume. The API has no Firestore access in this mode:
 * delete/markFailed are recorded as operations and returned to the worker, which applies them to
 * Firestore. Events the consumer did not touch (API down mid-batch, back-off) get no operation and
 * stay queued.
 */
final class BatchWebhookQueue implements WebhookQueue
{
    /** @var array<string, array{provider: string, id: string, op: string, attempts?: int, status?: int, error?: string}> */
    private array $operations = [];

    /** @param list<array<string, mixed>> $events */
    public function __construct(private array $events)
    {
    }

    public function pending(int $limit): array
    {
        return array_slice($this->events, 0, $limit);
    }

    public function delete(string $provider, string $id): void
    {
        $this->operations[$provider . '/' . $id] = ['provider' => $provider, 'id' => $id, 'op' => 'delete'];
    }

    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void
    {
        $this->operations[$provider . '/' . $id] = ['provider' => $provider, 'id' => $id, 'op' => 'markFailed', 'attempts' => $attempts, 'status' => $status, 'error' => mb_substr($error, 0, 500)];
    }

    /** @return list<array{provider: string, id: string, op: string, attempts?: int, status?: int, error?: string}> */
    public function operations(): array
    {
        return array_values($this->operations);
    }
}
