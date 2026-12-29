<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookWorkerService;

use ControleOnline\Integration\Tests\Service\WebhookWorker\FakeDispatcher;
use ControleOnline\Integration\Tests\Service\WebhookWorker\MemConsolidation;
use ControleOnline\Integration\Tests\Service\WebhookWorker\MemQueue;
use ControleOnline\Service\WebhookWorker\WebhookBatchProcessor;
use ControleOnline\Service\WebhookWorker\WorkerSignature;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use WebhookWorkerService\ApiClient;
use WebhookWorkerService\Metrics;
use WebhookWorkerService\Runner;
use WebhookWorkerService\Worker;

require_once __DIR__ . '/../Service/WebhookWorker/WebhookConsumerTest.php';
require_once __DIR__ . '/../../webhook-worker/src/bootstrap.php';
require_once __DIR__ . '/../../webhook-worker/src/Worker.php';
require_once __DIR__ . '/../../webhook-worker/src/ApiClient.php';
require_once __DIR__ . '/../../webhook-worker/src/Metrics.php';
require_once __DIR__ . '/../../webhook-worker/src/Runner.php';

/** Separate webhook worker (api-community#1086): Firestore queue -> API batch -> operations back to Firestore. */
final class WorkerTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef';

    private function event(string $provider, string $id, array $extra = []): array
    {
        return $extra + ['provider' => $provider, 'id' => $id, 'method' => 'POST', 'path' => '/webhook/' . $provider, 'query' => '', 'headers' => [], 'body' => '{}', 'bodyEncoding' => 'raw', 'attempts' => 0, 'receivedAt' => '2026-12-29T10:00:00Z'];
    }

    /** The API as the worker sees it: JSON over the wire, real WebhookBatchProcessor behind it. */
    private function api(FakeDispatcher $dispatcher, MemConsolidation $store, int &$calls = 0): \Closure
    {
        return static function (array $events) use ($dispatcher, $store, &$calls): array {
            ++$calls;
            $wire = json_decode((string) json_encode(['version' => 1, 'events' => $events]), true);
            [$status, $json] = WebhookBatchProcessor::handle($wire, $dispatcher, $store);

            return ['status' => $status, 'body' => json_decode((string) json_encode($json), true)];
        };
    }

    public function testEndToEndProcessesThroughTheApiAndEmptiesTheQueue(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('github', 'b'), $this->event('uber', 'c')]);
        $store = new MemConsolidation();
        $r = (new Worker($queue, $this->api(new FakeDispatcher([202, 200, 401], 'bad sig'), $store)))->round(100);

        self::assertSame(3, $r['sent']);
        self::assertSame(2, $r['done']);
        self::assertSame(1, $r['failed']);
        self::assertSame(['uber'], array_column($queue->events, 'provider'), 'refused event stays with attempt counted');
        self::assertSame(1, $queue->events[0]['attempts']);
        self::assertTrue($store->has('ifood', 'a') && $store->has('github', 'b'));
        self::assertNull($r['stopped']);
    }

    public function testSecondDeliveryOfTheSameEventIsNeverProcessedTwice(): void
    {
        // Answer lost after the API consolidated: the event is still in Firestore on the next round.
        $store = new MemConsolidation();
        $dispatcher = new FakeDispatcher([200, 200]);
        $lost = $this->api($dispatcher, $store);
        $lost([$this->event('ifood', 'a')]);

        $queue = new MemQueue([$this->event('ifood', 'a')]);
        (new Worker($queue, $this->api($dispatcher, $store)))->round(10);

        self::assertSame(1, $dispatcher->calls);
        self::assertSame([], $queue->events);
    }

    public function testApiDownOrRefusingStopsTheRoundAndTouchesNothing(): void
    {
        foreach ([0 => 'api_unavailable:0', 503 => 'api_unavailable:503', 500 => 'api_unavailable:500', 401 => 'api_refused:401', 404 => 'api_refused:404'] as $status => $reason) {
            $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b')]);
            $calls = 0;
            $send = static function () use ($status, &$calls): array {
                ++$calls;

                return ['status' => $status, 'body' => null];
            };
            $r = (new Worker($queue, $send, 1))->round(10);

            self::assertSame($reason, $r['stopped']);
            self::assertSame(1, $calls, 'no second batch after the API failed');
            self::assertCount(2, $queue->events);
            self::assertSame([], $queue->log);
            self::assertSame(0, $queue->events[0]['attempts'], 'API down is never an attempt');
        }
    }

    public function testHandlersDownInsideTheApiStopsFurtherBatches(): void
    {
        $queue = new MemQueue([$this->event('ifood', 'a'), $this->event('ifood', 'b')]);
        $calls = 0;
        $r = (new Worker($queue, $this->api(new FakeDispatcher([502]), new MemConsolidation(), $calls), 1))->round(10);

        self::assertSame('handlers_unavailable', $r['stopped']);
        self::assertSame(1, $calls);
        self::assertCount(2, $queue->events);
    }

    public function testBackoffEventsAreNotSentBatchesAreSplitAndDryRunSendsNothing(): void
    {
        $events = [$this->event('uber', 'w', ['attempts' => 3, 'lastAttemptAt' => '2026-12-29T09:59:00Z'])];
        for ($i = 0; $i < 45; ++$i) {
            $events[] = $this->event('ifood', 'e' . $i);
        }
        $calls = 0;
        $worker = new Worker(new MemQueue($events), $this->api(new FakeDispatcher(array_fill(0, 45, 200)), new MemConsolidation(), $calls), 20);
        $now = new \DateTimeImmutable('2026-12-29T10:00:00Z');

        $dry = $worker->round(100, null, true, $now);
        self::assertSame(45, $dry['dry']);
        self::assertSame(0, $calls);

        $r = $worker->round(100, null, false, $now);
        self::assertSame(1, $r['waiting'], 'attempt 3 waits 9 minutes');
        self::assertSame(3, $r['batches']);
        self::assertSame(45, $r['done']);

        $only = (new Worker(new MemQueue([$this->event('ifood', 'x'), $this->event('uber', 'y')]), $this->api(new FakeDispatcher([200]), new MemConsolidation())))->round(10, 'uber');
        self::assertSame(1, $only['read']);
    }

    public function testApiClientSignsTheCompleteBatchAndMapsTransportErrors(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], '{"version":1,"result":{"done":1},"operations":[]}'), new ConnectException('down', new Request('POST', '/'))]);
        $stack = HandlerStack::create($mock);
        $stack->push(static function (callable $handler) use (&$history): callable {
            return static function ($request, array $options) use ($handler, &$history) {
                $history[] = $request;

                return $handler($request, $options);
            };
        });
        $client = new ApiClient(new Client(['handler' => $stack]), 'https://api.example/', self::SECRET);

        $ok = $client->send([$this->event('ifood', 'a', ['body' => '{"order":"1"}'])]);
        self::assertSame(200, $ok['status']);
        $sent = $history[0];
        self::assertSame('https://api.example/webhook/internal/v1/events', (string) $sent->getUri());
        $body = (string) $sent->getBody();
        self::assertTrue(WorkerSignature::verify(self::SECRET, $sent->getHeaderLine('X-Worker-Timestamp'), $sent->getHeaderLine('X-Worker-Signature'), $body));
        self::assertSame('{"order":"1"}', json_decode($body, true)['events'][0]['body'], 'complete event goes to the API');

        self::assertSame(0, $client->send([$this->event('ifood', 'b')])['status']);
    }

    public function testMetricsCountRequestsBytesAndTimePerDestination(): void
    {
        $metrics = new Metrics();
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], str_repeat('x', 100))]));
        $stack->push($metrics->middleware('api'));
        (new Client(['handler' => $stack]))->request('POST', 'https://api.example/p', ['body' => str_repeat('y', 50)]);
        $line = $metrics->finish('cron', ['sent' => 1]);

        self::assertSame(1, $line['traffic']['api']['requests']);
        self::assertSame(100, $line['traffic']['api']['in']);
        self::assertGreaterThanOrEqual(50, $line['traffic']['api']['out']);
        self::assertIsInt($line['traffic']['api']['ms']);
        foreach (['wall_ms', 'cpu_user_ms', 'cpu_sys_ms', 'mem_peak_kb'] as $key) {
            self::assertIsInt($line[$key]);
        }
    }

    public function testRunnerIsOffWithoutTheFlagAndRefusesWeakConfiguration(): void
    {
        $env = static fn (array $values): \Closure => static fn (string $name): string => $values[$name] ?? '';

        self::assertSame('disabled', (new Runner($env([])))->run('cron', 10)['outcome']);
        $bad = (new Runner($env(['WEBHOOKS_CONSUME_ENABLED' => '1', 'WORKER_API_URL' => 'https://api.example', 'WEBHOOK_WORKER_API_SECRET' => 'short'])))->run('cron', 10);
        self::assertSame(1, $bad['code']);
        self::assertStringStartsWith('misconfigured', $bad['outcome']);
    }
}
