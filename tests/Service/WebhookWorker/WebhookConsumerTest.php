<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use ControleOnline\Service\WebhookWorker\WebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookQueue;
use PHPUnit\Framework\TestCase;

/** webhooks:consume core: process, consolidate, empty the queue, idempotent (api-platform-integration#455). */
final class WebhookConsumerTest extends TestCase
{
    private function event(string $provider, string $id, array $extra = []): array
    {
        return $extra + ['provider' => $provider, 'id' => $id, 'method' => 'POST', 'path' => '/webhook/' . $provider, 'query' => '', 'headers' => [], 'body' => '{}', 'bodyEncoding' => 'raw', 'attempts' => 0, 'receivedAt' => '2026-12-29T10:00:00Z'];
    }

    public function testProcessedEventIsConsolidatedThenRemovedFromTheQueue(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a')]);
        [$store, $dispatcher] = [new MemConsolidation($queue), new FakeDispatcher([202])];
        $r = (new WebhookConsumer($queue, $dispatcher, $store))->run(10);

        self::assertSame(1, $r['done']);
        self::assertSame([], $queue->events, 'Firebase stays empty');
        self::assertTrue($store->has('ifood', 'a'));
        self::assertSame(['consolidate:ifood:a', 'delete:ifood:a'], $queue->log, 'consolidation row first, delete after');
    }

    public function testCrashAfterConsolidationOnlyRepeatsTheDelete(): void
    {
        $store = new MemConsolidation();
        $store->record('ifood', 'a', 'done', 202, 1, new \DateTimeImmutable(), null, null, new \DateTimeImmutable());
        $queue = new MemQueue([$this->event('ifood', 'a')]);
        $dispatcher = new FakeDispatcher([500]);

        $r = (new WebhookConsumer($queue, $dispatcher, $store))->run(10);

        self::assertSame(0, $dispatcher->calls, 'never processed twice');
        self::assertSame([], $queue->events);
        self::assertSame(1, $r['skipped']);
    }

    public function testFailureStaysQueuedWithBackoffAndDiesAtTheLimit(): void
    {
        $queue = new MemQueue([$this->event('uber', 'u')]);
        $store = new MemConsolidation();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        $consumer = new WebhookConsumer($queue, new FakeDispatcher(array_fill(0, 20, 401), 'Invalid signature'), $store);

        self::assertSame(1, $consumer->run(10, null, false, $now)['failed']);
        self::assertSame(1, $queue->events[0]['attempts']);
        self::assertSame(401, $queue->events[0]['lastStatus']);
        // too soon: attempt 1 waits 1 minute
        self::assertSame(1, $consumer->run(10, null, false, $now->modify('+30 seconds'))['skipped']);

        $queue->events[0]['attempts'] = WebhookConsumer::MAX_ATTEMPTS - 1;
        unset($queue->events[0]['lastAttemptAt']);
        $r = $consumer->run(10, null, false, $now->modify('+2 hours'));

        self::assertSame(1, $r['dead']);
        self::assertSame([], $queue->events, 'dead letters leave Firebase too');
        self::assertTrue($store->has('uber', 'u'));
        self::assertSame('dead', $store->rows['uber:u']['status']);
        self::assertStringContainsString('Invalid signature', (string) $store->rows['uber:u']['error']);
        self::assertNotNull($store->rows['uber:u']['payload']);
    }

    public function testApiDownForMoreRoundsThanTheLimitKeepsEventsQueued(): void
    {
        // QA of #486: an outage longer than MAX_ATTEMPTS minutes must not turn the queue into dead letters.
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b'), $this->event('uber', 'c')]);
        $store = new MemConsolidation();
        $dispatcher = new FakeDispatcher([]);
        $consumer = new WebhookConsumer($queue, $dispatcher, $store);
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');

        foreach ([0, 502, 503, 504, 429] as $i => $down) {
            for ($round = 0; $round < WebhookConsumer::MAX_ATTEMPTS; ++$round) {
                $dispatcher->statuses = [$down];
                $r = $consumer->run(10, null, false, $now->modify('+' . ($i * 100 + $round) . ' minutes'));
                self::assertSame(1, $r['deferred'], "status $down defers");
                self::assertSame(0, $r['failed'] + $r['dead']);
            }
        }
        self::assertSame(5 * WebhookConsumer::MAX_ATTEMPTS, $dispatcher->calls, 'the round stops at the first unreachable answer');
        self::assertCount(3, $queue->events);
        self::assertSame([0, 0, 0], array_column($queue->events, 'attempts'), 'no attempt consumed');

        $dispatcher->statuses = [202, 202, 200];
        $r = $consumer->run(10, null, false, $now->modify('+1 day'));
        self::assertSame(3, $r['done'], 'API back: everything is processed');
        self::assertSame([], $queue->events);
    }

    public function testError500OnlyCountsWhenTheApiProvedHealthy(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b')]);
        $dispatcher = new FakeDispatcher([], 'Internal error');
        $consumer = new WebhookConsumer($queue, $dispatcher, new MemConsolidation());

        // every event 500: database/API down, nothing counted
        $dispatcher->statuses = [500, 500];
        self::assertSame(['failed' => 0, 'deferred' => 2], array_intersect_key($consumer->run(10), ['failed' => 1, 'deferred' => 1]));
        self::assertSame([0, 0], array_column($queue->events, 'attempts'));

        // one event 500 while the other is processed: the 500 is a handler bug for that event
        $dispatcher->statuses = [500, 202];
        $r = $consumer->run(10);
        self::assertSame([1, 1, 0], [$r['done'], $r['failed'], $r['deferred']]);
        self::assertSame('a', $queue->events[0]['id']);
        self::assertSame(1, $queue->events[0]['attempts']);
    }

    public function testHandlerRefusal4xxStillCountsAndProvesTheApiHealthy(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b')]);
        $dispatcher = new FakeDispatcher([500, 401], 'x');
        $r = (new WebhookConsumer($queue, $dispatcher, new MemConsolidation()))->run(10);

        self::assertSame(2, $r['failed'], '4xx is a real refusal and makes the 500 count too');
        self::assertSame([1, 1], array_column($queue->events, 'attempts'));
    }

    public function testProviderFilterAndDryRun(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('github', 'g')]);
        $dispatcher = new FakeDispatcher([200, 200]);
        $consumer = new WebhookConsumer($queue, $dispatcher, new MemConsolidation());

        self::assertSame(2, $consumer->run(10, null, true)['dry']);
        self::assertSame(0, $dispatcher->calls);
        self::assertCount(2, $queue->events);

        self::assertSame(1, $consumer->run(10, 'github')['done']);
        self::assertSame('ifood', $queue->events[0]['provider']);
    }

    public function testAfterEventHookRunsAfterEveryDispatch(): void
    {
        $n = 0;
        (new WebhookConsumer(new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b')]), new FakeDispatcher([200, 200]), new MemConsolidation(), function () use (&$n): void { ++$n; }))->run(10);
        self::assertSame(2, $n);
    }
}

final class MemQueue implements WebhookQueue
{
    public array $log = [];

    public function __construct(public array $events)
    {
    }

    public function pending(int $limit): array
    {
        return array_slice($this->events, 0, $limit);
    }

    public function delete(string $provider, string $id): void
    {
        $this->log[] = "delete:$provider:$id";
        $this->events = array_values(array_filter($this->events, static fn ($e) => !($e['provider'] === $provider && $e['id'] === $id)));
    }

    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void
    {
        foreach ($this->events as &$e) {
            if ($e['provider'] === $provider && $e['id'] === $id) {
                $e['attempts'] = $attempts;
                $e['lastStatus'] = $status;
                $e['lastAttemptAt'] = gmdate('Y-m-d\TH:i:s\Z', (new \DateTimeImmutable('2026-12-29 10:00:00'))->getTimestamp());
            }
        }
    }
}

final class FakeDispatcher implements WebhookDispatcher
{
    public int $calls = 0;
    /** @var list<array{0: string, 1: array}> */
    public array $seen = [];

    public function __construct(public array $statuses, private string $error = '')
    {
    }

    public function dispatch(string $id, array $event): array
    {
        ++$this->calls;
        $this->seen[] = [$id, $event];
        $status = array_shift($this->statuses) ?? 200;

        return [$status, $status >= 200 && $status < 300 ? '' : $this->error];
    }
}

final class MemConsolidation implements ConsolidationStore
{
    public array $rows = [];

    public function __construct(private readonly ?MemQueue $queue = null)
    {
    }

    public function has(string $provider, string $id): bool
    {
        return isset($this->rows["$provider:$id"]);
    }

    public function record(string $provider, string $id, string $status, int $httpStatus, int $attempts, \DateTimeImmutable $receivedAt, ?string $error, ?string $payload, \DateTimeImmutable $now): void
    {
        if ($this->queue !== null) {
            $this->queue->log[] = "consolidate:$provider:$id";
        }
        $this->rows["$provider:$id"] ??= ['status' => $status, 'error' => $error, 'payload' => $payload, 'attempts' => $attempts];
    }

    public function dead(?string $provider, ?\DateTimeImmutable $receivedSince, int $limit): array
    {
        $rows = [];
        foreach ($this->rows as $key => $row) {
            [$p, $id] = explode(':', $key, 2);
            if ($row['status'] === self::DEAD && ($provider === null || $provider === $p)) {
                $rows[] = ['provider' => $p, 'id' => $id, 'attempts' => $row['attempts'] ?? 10, 'receivedAt' => null, 'payload' => $row['payload']];
            }
        }

        return array_slice($rows, 0, $limit);
    }

    public function resolveDead(string $provider, string $id, string $status, int $httpStatus, int $attempts, ?string $error, \DateTimeImmutable $now): void
    {
        $this->rows["$provider:$id"] = ['status' => $status, 'error' => $error, 'payload' => $status === self::DONE ? null : $this->rows["$provider:$id"]['payload'], 'attempts' => $attempts, 'httpStatus' => $httpStatus];
    }

    public function purge(\DateTimeImmutable $doneBefore, \DateTimeImmutable $deadBefore, int $limit): int
    {
        return 0;
    }
}
