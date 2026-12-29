<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * webhooks:replay-dead (api-platform-integration#455): sends the `dead` events kept in the central
 * database (webhook_consolidation.payload) to the current handler again, e.g. after a handler bug was
 * fixed. Same status rules as the consumer:
 *   2xx                      -> row becomes `done` (payload cleared)
 *   transient (API down)     -> the run stops, rows untouched
 *   500 / 4xx                -> stays `dead` with the new status/error and one more attempt
 * Idempotent per provider + event id: the handlers already deduplicate by the provider event id.
 */
final class DeadLetterReplayer
{
    /** @param \Closure(): void|null $afterEvent restores the central database / clears the entity manager */
    public function __construct(
        private readonly ConsolidationStore $consolidation,
        private readonly WebhookDispatcher $dispatcher,
        private readonly ?\Closure $afterEvent = null,
    ) {
    }

    /** @return array{read: int, done: int, dead: int, deferred: int, invalid: int, dry: int} */
    public function replay(?string $provider, ?\DateTimeImmutable $receivedSince, int $limit, bool $dryRun = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $rows = $this->consolidation->dead($provider, $receivedSince, $limit);
        $result = ['read' => count($rows), 'done' => 0, 'dead' => 0, 'deferred' => 0, 'invalid' => 0, 'dry' => 0];

        foreach ($rows as $index => $row) {
            $event = json_decode((string) $row['payload'], true);
            if (!is_array($event) || !is_string($event['path'] ?? null) || $event['path'] === '') {
                ++$result['invalid'];
                continue;
            }
            if ($dryRun) {
                ++$result['dry'];
                continue;
            }

            [$status, $error] = $this->dispatcher->dispatch($row['id'], $event + ['provider' => $row['provider'], 'id' => $row['id']]);
            ($this->afterEvent)?->__invoke();

            if (DispatchOutcome::isTransient($status)) {
                $result['deferred'] += count($rows) - $index;
                break;
            }
            $success = DispatchOutcome::isSuccess($status);
            $this->consolidation->resolveDead(
                $row['provider'],
                $row['id'],
                $success ? ConsolidationStore::DONE : ConsolidationStore::DEAD,
                $status,
                $row['attempts'] + 1,
                $success ? null : $error,
                $now,
            );
            ++$result[$success ? 'done' : 'dead'];
        }

        return $result;
    }
}
