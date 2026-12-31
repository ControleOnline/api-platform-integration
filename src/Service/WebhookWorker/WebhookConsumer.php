<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * Processing of a batch of queued events (api-platform-integration#455), run by the API (BatchProcessor).
 * For each event:
 *
 *   1. already consolidated (a previous run died after consolidating, before deleting)  -> delete from the queue
 *   2. dispatch to the current handler (writes the tenant `integration` row) and process that row
 *   3. 2xx  -> consolidation row (central database) first, then delete from the queue
 *      API unavailable (DispatchOutcome::isTransient: unreachable, 429, 502/503/504) -> the round stops
 *               right there and nothing is counted: the events stay queued without consuming attempts,
 *               so an outage of any length is processed when the API comes back (QA of #486). Stopping
 *               also keeps one run from waiting the timeout per event and overlapping the next cron.
 *      500   -> ambiguous (API/database down or a handler bug for this event): it only counts as an
 *               attempt when the same round proved the API healthy (another event got 2xx/4xx);
 *               otherwise it is deferred, untouched.
 *      processing failed   -> attempt counted, the row runs again (Messenger or the next attempt); once the
 *               row has no retries left the event is dead at once; busy -> untouched, the others go on
 *      other (4xx: handler refused, e.g. invalid signature) -> attempt counted in the queue with a growing
 *               back-off; at MAX_ATTEMPTS the event is moved to the central database as `dead` (with its
 *               payload, replayable with webhooks:replay-dead) and deleted, so the queue is always empty
 *
 * Order "consolidate, then delete" + UNIQUE(provider, event id) make it idempotent: a crash between the
 * two steps only repeats the delete, never the processing.
 */
final class WebhookConsumer
{
    public const MAX_ATTEMPTS = 10;

    /**
     * @param \Closure(): void|null $afterEvent restores the central database / clears the entity manager
     * @param \Closure(): bool|null $expired    time budget of the run: once true, the rest stays queued
     */
    public function __construct(
        private readonly WebhookQueue $queue,
        private readonly WebhookDispatcher $dispatcher,
        private readonly ConsolidationStore $consolidation,
        private readonly ?\Closure $afterEvent = null,
        private readonly ?\Closure $expired = null,
    ) {
    }

    /** @return array{read: int, done: int, failed: int, dead: int, skipped: int, deferred: int, dry: int} */
    public function run(int $limit, ?string $only = null, bool $dryRun = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $result = ['read' => 0, 'done' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'deferred' => 0, 'dry' => 0];
        $healthy = false;
        $ambiguous = [];

        foreach ($this->queue->pending($limit) as $event) {
            $provider = (string) $event['provider'];
            $id = (string) $event['id'];
            if ($only !== null && $only !== $provider) {
                continue;
            }
            ++$result['read'];
            $attempts = (int) ($event['attempts'] ?? 0);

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

            if ($this->expired !== null && ($this->expired)()) {
                break;
            }

            [$status, $error] = $this->dispatcher->dispatch($id, $event);
            ($this->afterEvent)?->__invoke();

            if (DispatchOutcome::isTransient($status)) {
                // API down: this event and the rest of the batch wait for the next run, untouched.
                ++$result['deferred'];
                break;
            }
            if ($status === DispatchOutcome::PROCESSING_BUSY) {
                ++$result['deferred'];
                continue;
            }
            if ($status === 500) {
                $ambiguous[] = [$event, $status, $error];
                continue;
            }
            $healthy = true;
            $this->settle($event, $status, $error, $now, $result);
        }

        foreach ($ambiguous as [$event, $status, $error]) {
            if ($healthy) {
                $this->settle($event, $status, $error, $now, $result);
            } else {
                ++$result['deferred'];
            }
        }

        return $result;
    }

    private function settle(array $event, int $status, string $error, \DateTimeImmutable $now, array &$result): void
    {
        $provider = (string) $event['provider'];
        $id = (string) $event['id'];
        $attempts = (int) ($event['attempts'] ?? 0) + 1;
        $received = new \DateTimeImmutable((string) ($event['receivedAt'] ?? 'now'));

        if (DispatchOutcome::isSuccess($status)) {
            $this->consolidation->record($provider, $id, ConsolidationStore::DONE, $status, $attempts, $received, null, null, $now);
            $this->queue->delete($provider, $id);
            ++$result['done'];
        } elseif ($attempts >= self::MAX_ATTEMPTS || $status === DispatchOutcome::PROCESSING_FAILED) {
            $this->consolidation->record($provider, $id, ConsolidationStore::DEAD, $status, $attempts, $received, $error, StoredRequest::payload($event), $now);
            $this->queue->delete($provider, $id);
            ++$result['dead'];
        } else {
            $this->queue->markFailed($provider, $id, $attempts, $status, $error);
            ++$result['failed'];
        }
    }

    /** Back-off: attempt n waits n^2 minutes after the last try (1, 4, 9, ... 81 min). */
    private function due(array $event, int $attempts, \DateTimeImmutable $now): bool
    {
        $last = isset($event['lastAttemptAt']) ? strtotime((string) $event['lastAttemptAt']) : false;

        return $last === false || $now->getTimestamp() >= $last + $attempts * $attempts * 60;
    }
}
