<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * API side of the internal endpoint POST /webhook/internal/v1/events (api-community#1086).
 *
 * The separate worker has no database credential (Luiz, 29/12 00:44): it reads the Firestore queue and
 * sends a batch of complete events here. This runs the same WebhookConsumer as webhooks:consume over
 * the batch (BatchWebhookQueue), so back-off, "API down is not an attempt", the 500 rule, dead letters
 * and the idempotent consolidation (UNIQUE provider+id in the central database) are one code path.
 *
 * Contract v1 (stable; a breaking change gets /v2):
 *   request  {"version": 1, "events": [{"provider", "id", "method", "path", "query", "headers", "body",
 *             "bodyEncoding", "attempts", "receivedAt", "lastAttemptAt"?}, ...]}   (max MAX_EVENTS)
 *   response {"version": 1, "result": {read, done, failed, dead, skipped, deferred, dry},
 *             "operations": [{"provider", "id", "op": "delete"} | {"provider", "id", "op": "markFailed",
 *             "attempts", "status", "error"}]}
 * The worker applies the operations to Firestore; result.deferred > 0 means the handlers' API was not
 * available and the worker must stop the round.
 */
final class WebhookBatchProcessor
{
    public const VERSION = 1;
    public const MAX_EVENTS = 50;

    /**
     * @param mixed $payload decoded request body
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body
     */
    public static function handle(mixed $payload, WebhookDispatcher $dispatcher, ConsolidationStore $consolidation, ?\Closure $afterEvent = null, ?\DateTimeImmutable $now = null): array
    {
        $events = self::validate($payload);
        if (is_string($events)) {
            return [400, ['version' => self::VERSION, 'error' => $events]];
        }
        $queue = new BatchWebhookQueue($events);
        $result = (new WebhookConsumer($queue, $dispatcher, $consolidation, $afterEvent))->run(count($events), null, false, $now);

        return [200, ['version' => self::VERSION, 'result' => $result, 'operations' => $queue->operations()]];
    }

    /** @return list<array<string, mixed>>|string the events, or why the batch is refused */
    private static function validate(mixed $payload): array|string
    {
        if (!is_array($payload) || ($payload['version'] ?? null) !== self::VERSION) {
            return 'unsupported version (expected ' . self::VERSION . ')';
        }
        $events = $payload['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || $events === []) {
            return 'events must be a non-empty list';
        }
        if (count($events) > self::MAX_EVENTS) {
            return 'at most ' . self::MAX_EVENTS . ' events per batch';
        }
        foreach ($events as $i => $event) {
            if (!is_array($event)
                || preg_match('/^[a-z0-9_]{1,40}$/', (string) ($event['provider'] ?? '')) !== 1
                || preg_match('/^[A-Za-z0-9_-]{1,128}$/', (string) ($event['id'] ?? '')) !== 1
                || !is_string($event['path'] ?? null) || !str_starts_with($event['path'], '/')
            ) {
                return 'invalid event at index ' . $i . ' (provider, id and path are required)';
            }
        }

        return $events;
    }
}
