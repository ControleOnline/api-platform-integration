<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Service\WebhookWorker\WebhookBatchProcessor;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WebhookConsumerTest.php';

/** Internal endpoint of the separate worker: same WebhookConsumer, Firestore operations returned (api-community#1086). */
final class WebhookBatchProcessorTest extends TestCase
{
    private function event(string $provider, string $id, array $extra = []): array
    {
        return $extra + ['provider' => $provider, 'id' => $id, 'method' => 'POST', 'path' => '/webhook/' . $provider, 'query' => '', 'headers' => ['x-a' => '1'], 'body' => '{"n":1}', 'bodyEncoding' => 'raw', 'attempts' => 0, 'receivedAt' => '2026-12-29T10:00:00Z'];
    }

    public function testDoneEventIsConsolidatedAndTheWorkerIsToldToDeleteIt(): void
    {
        $store = new MemConsolidation();
        $dispatcher = new FakeDispatcher([202]);
        [$status, $json] = WebhookBatchProcessor::handle(['version' => 1, 'events' => [$this->event('ifood', 'a')]], $dispatcher, $store);

        self::assertSame(200, $status);
        self::assertSame(1, $json['result']['done']);
        self::assertSame([['provider' => 'ifood', 'id' => 'a', 'op' => 'delete']], $json['operations']);
        self::assertTrue($store->has('ifood', 'a'));
        self::assertSame('{"n":1}', $dispatcher->seen[0][1]['body'], 'complete event reaches the handler');
        self::assertSame(['x-a' => '1'], $dispatcher->seen[0][1]['headers']);
    }

    public function testRefusalBecomesMarkFailedAndTheLastAttemptDies(): void
    {
        $store = new MemConsolidation();
        [, $json] = WebhookBatchProcessor::handle(['version' => 1, 'events' => [
            $this->event('uber', 'u'),
            $this->event('uber', 'v', ['attempts' => WebhookConsumer::MAX_ATTEMPTS - 1]),
        ]], new FakeDispatcher([401, 401], 'Invalid signature'), $store, null, new \DateTimeImmutable('2026-12-29 12:00:00'));

        self::assertSame(['provider' => 'uber', 'id' => 'u', 'op' => 'markFailed', 'attempts' => 1, 'status' => 401, 'error' => 'Invalid signature'], $json['operations'][0]);
        self::assertSame(['provider' => 'uber', 'id' => 'v', 'op' => 'delete'], $json['operations'][1], 'dead letter leaves Firebase');
        self::assertSame('dead', $store->rows['uber:v']['status']);
        self::assertNotNull($store->rows['uber:v']['payload']);
    }

    public function testHandlersDownLeaveTheRestUntouchedAndReportDeferred(): void
    {
        $dispatcher = new FakeDispatcher([503]);
        [, $json] = WebhookBatchProcessor::handle(['version' => 1, 'events' => [$this->event('ifood', 'a'), $this->event('ifood', 'b')]], $dispatcher, new MemConsolidation());

        self::assertSame(1, $dispatcher->calls, 'stops at the first transient');
        self::assertSame(1, $json['result']['deferred']);
        self::assertSame([], $json['operations'], 'nothing counted, everything stays queued');
    }

    public function testAlreadyConsolidatedEventIsOnlyDeletedNeverProcessedTwice(): void
    {
        $store = new MemConsolidation();
        $store->record('github', 'g', 'done', 200, 1, new \DateTimeImmutable(), null, null, new \DateTimeImmutable());
        $dispatcher = new FakeDispatcher([200]);
        [, $json] = WebhookBatchProcessor::handle(['version' => 1, 'events' => [$this->event('github', 'g')]], $dispatcher, $store);

        self::assertSame(0, $dispatcher->calls);
        self::assertSame([['provider' => 'github', 'id' => 'g', 'op' => 'delete']], $json['operations']);
    }

    public function testInvalidBatchesAreRefusedWithoutProcessing(): void
    {
        $dispatcher = new FakeDispatcher([200]);
        foreach ([
            null,
            ['version' => 2, 'events' => [$this->event('ifood', 'a')]],
            ['version' => 1, 'events' => []],
            ['version' => 1, 'events' => array_fill(0, WebhookBatchProcessor::MAX_EVENTS + 1, $this->event('ifood', 'a'))],
            ['version' => 1, 'events' => [$this->event('../x', 'a')]],
            ['version' => 1, 'events' => [$this->event('ifood', 'a/b')]],
            ['version' => 1, 'events' => [$this->event('ifood', 'a', ['path' => 'http://evil/'])]],
        ] as $payload) {
            self::assertSame(400, WebhookBatchProcessor::handle($payload, $dispatcher, new MemConsolidation())[0]);
        }
        self::assertSame(0, $dispatcher->calls);
    }
}
