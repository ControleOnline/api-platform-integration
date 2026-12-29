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

    public function __construct(private array $statuses, private string $error = '')
    {
    }

    public function dispatch(string $id, array $event): array
    {
        ++$this->calls;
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
        $this->rows["$provider:$id"] ??= ['status' => $status, 'error' => $error, 'payload' => $payload];
    }

    public function purge(\DateTimeImmutable $doneBefore, \DateTimeImmutable $deadBefore, int $limit): int
    {
        return 0;
    }
}
