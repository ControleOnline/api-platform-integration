<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * API side of the webhook worker (api-platform-integration#455): the worker has no database credential,
 * it sends the events of Firebase in batches and the API processes them (handlers write the tenant
 * `integration` row), keeps the consolidation in the central database and says what to do with each one.
 */
final class BatchProcessor
{
    public const MAX_EVENTS = 100;

    public function __construct(private readonly ConsolidationStore $consolidation)
    {
    }

    /**
     * @param list<mixed> $events
     * @param \Closure(): void $restore returns to the central database (before the batch and after each event)
     * @return array{results: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function process(array $events, WebhookDispatcher $dispatcher, \Closure $restore, int $seconds = 25): array
    {
        $valid = [];
        foreach (array_slice($events, 0, self::MAX_EVENTS) as $event) {
            if (is_array($event)
                && is_string($event['provider'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $event['provider']) === 1
                && is_string($event['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $event['id']) === 1) {
                $valid[] = $event;
            }
        }
        $queue = new RequestQueue($valid);
        // The request itself was switched to the tenant of the API host: consolidation is central.
        $restore();
        $deadline = microtime(true) + max(1, $seconds);
        $summary = (new WebhookConsumer(
            $queue,
            new GuardedDispatcher($dispatcher),
            $this->consolidation,
            $restore,
            static fn (): bool => microtime(true) >= $deadline,
        ))->run(self::MAX_EVENTS);

        $results = $queue->results();
        if ($dispatcher instanceof KernelWebhookDispatcher) {
            foreach ($results as $index => $result) {
                $stored = $result['action'] === 'delete' ? $dispatcher->stored($result['id']) : null;
                if ($stored !== null) {
                    $results[$index]['execute'] = $stored;
                }
            }
        }

        return ['results' => $results, 'summary' => $summary];
    }
}
