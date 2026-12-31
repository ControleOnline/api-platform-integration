<?php

declare(strict_types=1);

namespace WebhookWorker;

/**
 * Webhook worker (api-platform-integration#455). It has no database credential: it takes events from
 * Firebase, sends them in batches to the internal endpoint of the API (which processes and records them)
 * and applies the answer: delete the event, register a failed attempt or leave it for later.
 * An event only leaves Firebase after the API stored it in MySQL. Then the worker asks the API to execute what was
 * stored, waits for the end and finishes: nothing depends on a schedule.
 */
final class Worker
{
    private const PAGE = 100;
    private const IDENTITY = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/identity?format=full&audience=';
    private const BATCH_EVENTS = 20;
    /** Seconds before asking again for a row that was busy or when the API did not answer (deploy). */
    private const EXECUTE_WAITS = [2, 5, 10, 20, 30];
    private const BATCH_BYTES = 4_000_000;

    /** @param \Closure(string): string $env */
    public function __construct(private readonly Queues $queues, private readonly \Closure $env, private readonly \Closure $http, private readonly ?\Closure $sleep = null)
    {
    }

    /** One event, the one the Firebase trigger announced. */
    public function one(string $provider, string $id): array
    {
        $summary = self::emptySummary();
        $queue = $this->queues->of($provider);
        $event = $queue->get($provider, $id);
        if ($event !== null) {
            $this->send($queue, [$event], $summary);
        }

        return $summary;
    }

    /**
     * One whole queue, by hand (bin/consume.php): the project of $provider, or of the providers without one when it is empty.
     * No schedule calls it: each event is tried again by whoever announced it.
     */
    public function drain(string $provider = '', int $seconds = 240): array
    {
        $queue = $this->queues->of($provider);
        $summary = self::emptySummary();
        $deadline = microtime(true) + $seconds;
        do {
            $events = $queue->pending(self::PAGE);
            $deleted = $summary['deleted'];
            foreach (self::batches($events) as $batch) {
                $this->send($queue, $batch, $summary);
                if (microtime(true) >= $deadline) {
                    return $summary;
                }
            }
        } while (count($events) === self::PAGE && $summary['deleted'] > $deleted);

        return $summary;
    }

    public function count(string $provider = ''): int
    {
        return count($this->queues->of($provider)->pending(500));
    }

    /** @return iterable<list<array<string, mixed>>> */
    private static function batches(array $events): iterable
    {
        $batch = [];
        $bytes = 0;
        foreach ($events as $event) {
            $size = strlen((string) ($event['body'] ?? '')) + 2000;
            if ($batch !== [] && (count($batch) >= self::BATCH_EVENTS || $bytes + $size > self::BATCH_BYTES)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }
            $batch[] = $event;
            $bytes += $size;
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /** @throws \RuntimeException when the API did not answer 200: nothing changes in Firebase */
    private function send(Firestore $queue, array $events, array &$summary): void
    {
        [$status, $body] = $this->api('batch', ['events' => $events]);
        $answer = json_decode($body, true);
        if ($status !== 200 || !is_array($answer['results'] ?? null)) {
            throw new \RuntimeException('API batch failed: HTTP ' . $status);
        }
        $summary['sent'] += count($events);
        $attempts = [];
        foreach ($events as $event) {
            $attempts[$event['provider'] . '/' . $event['id']] = (int) ($event['attempts'] ?? 0);
        }
        $stored = [];
        foreach ($answer['results'] as $result) {
            $provider = (string) ($result['provider'] ?? '');
            $id = (string) ($result['id'] ?? '');
            switch ($result['action'] ?? 'keep') {
                case 'delete':
                    $queue->delete($provider, $id);
                    ++$summary['deleted'];
                    if (is_array($result['execute'] ?? null)) {
                        $stored[] = $result['execute'];
                    }
                    break;
                case 'retry':
                    $queue->markFailed($provider, $id, (int) ($result['attempts'] ?? 1), (int) ($result['status'] ?? 0), (string) ($result['error'] ?? ''));
                    ++$summary['retry'];
                    break;
                default:
                    // Already failed before = inside its back-off; else try again soon.
                    ++$summary[($attempts["$provider/$id"] ?? 0) > 0 ? 'waiting' : 'kept'];
            }
        }
        foreach ($stored as $rows) {
            $this->execute($rows, $summary);
        }
    }

    /**
     * The event is already safe in MySQL: whatever happens here, the API has delayed messages that execute the row
     * later. "retry" is a failure the API runs again by itself.
     *
     * @param array{domain: string, rows: list<int>} $stored
     */
    private function execute(array $stored, array &$summary): void
    {
        $pending = $stored['rows'];
        foreach ([0, ...self::EXECUTE_WAITS] as $wait) {
            if ($wait > 0) {
                $this->sleep === null ? sleep($wait) : ($this->sleep)($wait);
            }
            [$status, $body] = $this->api('execute', ['domain' => $stored['domain'], 'rows' => $pending]);
            $states = $status === 200 ? (array) (json_decode($body, true)['rows'] ?? []) : [];
            foreach ($states as $row => $state) {
                if ($state !== 'busy') {
                    ++$summary[$state === 'done' ? 'executed' : 'unfinished'];
                    $pending = array_values(array_diff($pending, [(int) $row]));
                }
            }
            if ($pending === []) {
                return;
            }
        }
        $summary['unfinished'] += count($pending);
        error_log('[webhook-worker] left to the API: rows ' . implode(',', $pending));
    }

    /** @return array{0: int, 1: string} */
    private function api(string $action, array $payload): array
    {
        $api = rtrim(($this->env)('WEBHOOK_API_URL'), '/');
        $token = ($this->env)('WEBHOOK_WORKER_TOKEN');
        if ($api === '' || $token === '') {
            throw new \RuntimeException('WEBHOOK_API_URL and WEBHOOK_WORKER_TOKEN are required');
        }
        $headers = ['Content-Type: application/json', 'X-Webhook-Worker-Token: ' . $token];
        $audience = ($this->env)('WEBHOOK_API_AUDIENCE');
        if ($audience !== '') {
            $headers[] = 'X-Webhook-Worker-Identity: ' . $this->identity($audience);
        }

        return ($this->http)('POST', $api . '/webhook/internal/v1/' . $action, (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $headers, 90);
    }

    /** Google-signed token of the service account of the runtime (Cloud Run); there is none outside Google. */
    private function identity(string $audience): string
    {
        [$status, $body] = ($this->http)('GET', self::IDENTITY . rawurlencode($audience), '', ['Metadata-Flavor: Google'], 5);
        if ($status !== 200 || trim($body) === '') {
            throw new \RuntimeException('Could not get the identity token: HTTP ' . $status);
        }

        return trim($body);
    }

    private static function emptySummary(): array
    {
        return ['sent' => 0, 'deleted' => 0, 'retry' => 0, 'kept' => 0, 'waiting' => 0, 'executed' => 0, 'unfinished' => 0];
    }
}
