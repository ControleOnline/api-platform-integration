<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * webhooks:consume (api-platform-integration#455). For each event in the queue:
 *
 *   1. already consolidated (a previous run died after consolidating, before deleting)  -> delete from the queue
 *   2. dispatch to the current handler (writes the tenant `integration` row / processes)
 *   3. 2xx  -> consolidation row (central database) first, then delete from the queue
 *      other -> attempt counted in the queue with a growing back-off; at MAX_ATTEMPTS the event is moved
 *               to the central database as `dead` (with its payload) and deleted, so the queue is always empty
 *
 * Order "consolidate, then delete" + UNIQUE(provider, event id) make it idempotent: a crash between the
 * two steps only repeats the delete, never the processing.
 */
final class WebhookConsumer
{
    public const MAX_ATTEMPTS = 10;

    /** @param \Closure(): void|null $afterEvent restores the central database / clears the entity manager */
    public function __construct(
        private readonly WebhookQueue $queue,
        private readonly WebhookDispatcher $dispatcher,
        private readonly ConsolidationStore $consolidation,
        private readonly ?\Closure $afterEvent = null,
    ) {
    }

    /** @return array{read: int, done: int, failed: int, dead: int, skipped: int, dry: int} */
    public function run(int $limit, ?string $only = null, bool $dryRun = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $result = ['read' => 0, 'done' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'dry' => 0];

        foreach ($this->queue->pending($limit) as $event) {
            $provider = (string) $event['provider'];
            $id = (string) $event['id'];
            if ($only !== null && $only !== $provider) {
                continue;
            }
            ++$result['read'];
            $attempts = (int) ($event['attempts'] ?? 0);
            $received = new \DateTimeImmutable((string) ($event['receivedAt'] ?? 'now'));

            if ($dryRun) {
                ++$result['dry'];
                continue;
            }
            if ($this->consolidation->has($provider, $id)) {
                $this->queue->delete($provider, $id);
                ++$result['skipped'];
                continue;
            }
            if ($attempts > 0 && !$this->due($event, $attempts, $now)) {
                ++$result['skipped'];
                continue;
            }

            [$status, $error] = $this->dispatcher->dispatch($id, $event);
            ($this->afterEvent)?->__invoke();

            if ($status >= 200 && $status < 300) {
                $this->consolidation->record($provider, $id, ConsolidationStore::DONE, $status, $attempts + 1, $received, null, null, $now);
                $this->queue->delete($provider, $id);
                ++$result['done'];
            } elseif ($attempts + 1 >= self::MAX_ATTEMPTS) {
                $this->consolidation->record($provider, $id, ConsolidationStore::DEAD, $status, $attempts + 1, $received, $error, json_encode([
                    'method' => $event['method'] ?? null, 'path' => $event['path'] ?? null, 'query' => $event['query'] ?? null,
                    'headers' => $event['headers'] ?? [], 'body' => $event['body'] ?? '', 'bodyEncoding' => $event['bodyEncoding'] ?? 'raw',
                ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: null, $now);
                $this->queue->delete($provider, $id);
                ++$result['dead'];
            } else {
                $this->queue->markFailed($provider, $id, $attempts + 1, $status, $error);
                ++$result['failed'];
            }
        }

        return $result;
    }

    /** Back-off: attempt n waits n^2 minutes after the last try (1, 4, 9, ... 81 min). */
    private function due(array $event, int $attempts, \DateTimeImmutable $now): bool
    {
        $last = isset($event['lastAttemptAt']) ? strtotime((string) $event['lastAttemptAt']) : false;

        return $last === false || $now->getTimestamp() >= $last + $attempts * $attempts * 60;
    }
}
