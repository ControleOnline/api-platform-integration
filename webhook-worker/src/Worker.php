<?php

declare(strict_types=1);

namespace WebhookWorkerService;

use ControleOnline\Service\WebhookWorker\DispatchOutcome;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use ControleOnline\Service\WebhookWorker\WebhookQueue;

/**
 * One round of the separate webhook worker (api-community#1086): Firestore queue -> API in batches ->
 * Firestore operations returned by the API. No business rule and no database here: the API runs the
 * same WebhookConsumer as webhooks:consume (WebhookBatchProcessor) and decides delete / markFailed.
 *
 * Stops the round, touching nothing else, when the API is down (DispatchOutcome transient, any 5xx of
 * the batch call, or result.deferred > 0) or refuses the call (401/404/400: configuration problem).
 */
final class Worker
{
    /** @param \Closure(list<array<string, mixed>>): array{status: int, body: ?array} $send */
    public function __construct(
        private readonly WebhookQueue $queue,
        private readonly \Closure $send,
        private readonly int $batchSize = 20,
    ) {
    }

    /** @return array<string, int|string|null> */
    public function round(int $limit, ?string $only = null, bool $dryRun = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $stats = ['read' => 0, 'waiting' => 0, 'sent' => 0, 'batches' => 0, 'done' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'deferred' => 0, 'dry' => 0, 'stopped' => null];

        $due = [];
        foreach ($this->queue->pending($limit) as $event) {
            if ($only !== null && $only !== (string) $event['provider']) {
                continue;
            }
            ++$stats['read'];
            if (!WebhookConsumer::isDue($event, $now)) {
                ++$stats['waiting'];
                continue;
            }
            $due[] = $event;
        }
        if ($dryRun) {
            $stats['dry'] = count($due);

            return $stats;
        }

        foreach (array_chunk($due, max(1, min($this->batchSize, 50))) as $batch) {
            $response = ($this->send)($batch);
            ++$stats['batches'];
            $status = $response['status'];
            if ($status !== 200 || !is_array($response['body']) || !is_array($response['body']['operations'] ?? null)) {
                $stats['deferred'] += count($batch);
                $stats['stopped'] = DispatchOutcome::isTransient($status) || $status >= 500 ? 'api_unavailable:' . $status : 'api_refused:' . $status;
                break;
            }
            $stats['sent'] += count($batch);
            foreach ($response['body']['operations'] as $op) {
                $this->apply((array) $op);
            }
            foreach (['done', 'failed', 'dead', 'skipped', 'deferred'] as $key) {
                $stats[$key] += (int) ($response['body']['result'][$key] ?? 0);
            }
            if ((int) ($response['body']['result']['deferred'] ?? 0) > 0) {
                $stats['stopped'] = 'handlers_unavailable';
                break;
            }
        }

        return $stats;
    }

    private function apply(array $op): void
    {
        $provider = (string) ($op['provider'] ?? '');
        $id = (string) ($op['id'] ?? '');
        if ($provider === '' || $id === '') {
            return;
        }
        match ($op['op'] ?? null) {
            'delete' => $this->queue->delete($provider, $id),
            'markFailed' => $this->queue->markFailed($provider, $id, (int) ($op['attempts'] ?? 1), (int) ($op['status'] ?? 0), (string) ($op['error'] ?? '')),
            default => null,
        };
    }
}
