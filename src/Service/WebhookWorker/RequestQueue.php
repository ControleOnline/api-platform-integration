<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * The batch sent by the worker, seen by WebhookConsumer as a queue: nothing is read from or written to
 * Firebase here. What the consumer does to the queue becomes the answer to the worker, which applies it
 * to Firebase: delete -> "delete", failed attempt -> "retry", untouched -> "keep".
 */
final class RequestQueue implements WebhookQueue
{
    /** @var array<string, array<string, mixed>> */
    private array $actions = [];

    /** @param list<array<string, mixed>> $events */
    public function __construct(private readonly array $events = [])
    {
    }

    public function pending(int $limit): array
    {
        return array_slice($this->events, 0, $limit);
    }

    public function delete(string $provider, string $id): void
    {
        $this->actions["$provider/$id"] = ['action' => 'delete'];
    }

    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void
    {
        $this->actions["$provider/$id"] = ['action' => 'retry', 'attempts' => $attempts, 'status' => $status, 'error' => $error];
    }

    /** @return list<array<string, mixed>> one entry per event of the batch */
    public function results(): array
    {
        return array_map(
            fn (array $e): array => ['provider' => (string) $e['provider'], 'id' => (string) $e['id']]
                + ($this->actions[$e['provider'] . '/' . $e['id']] ?? ['action' => 'keep']),
            $this->events,
        );
    }
}
