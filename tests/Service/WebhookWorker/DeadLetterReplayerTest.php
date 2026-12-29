<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\DeadLetterReplayer;
use ControleOnline\Service\WebhookWorker\StoredRequest;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WebhookConsumerTest.php';

/** webhooks:replay-dead: dead events in the central database go back to the handler (api-platform-integration#455). */
final class DeadLetterReplayerTest extends TestCase
{
    private function deadStore(array $ids): MemConsolidation
    {
        $store = new MemConsolidation();
        $t = new \DateTimeImmutable('2026-12-29 10:00:00');
        foreach ($ids as [$provider, $id]) {
            $store->record($provider, $id, ConsolidationStore::DEAD, 401, WebhookConsumer::MAX_ATTEMPTS, $t, 'Invalid signature', StoredRequest::payload([
                'method' => 'POST', 'path' => '/webhook/' . $provider, 'query' => '', 'headers' => ['x-test' => $id], 'body' => base64_encode("\xff" . $id), 'bodyEncoding' => 'base64',
            ]), $t);
        }

        return $store;
    }

    public function testDeadEventGoesBackToTheHandlerAndBecomesDone(): void
    {
        $store = $this->deadStore([['ifood', 'a']]);
        $dispatcher = new FakeDispatcher([202]);
        $r = (new DeadLetterReplayer($store, $dispatcher))->replay(null, null, 10);

        self::assertSame(['read' => 1, 'done' => 1, 'dead' => 0, 'deferred' => 0, 'invalid' => 0, 'dry' => 0], $r);
        [$id, $event] = $dispatcher->seen[0];
        self::assertSame(['a', '/webhook/ifood', ['x-test' => 'a'], "\xffa"], [$id, $event['path'], $event['headers'], StoredRequest::body($event)], 'same path, headers and raw bytes');
        self::assertSame('done', $store->rows['ifood:a']['status']);
        self::assertNull($store->rows['ifood:a']['payload']);
        self::assertSame([], $store->dead(null, null, 10));
    }

    public function testApiDownStopsWithoutTouchingTheDeadRows(): void
    {
        $store = $this->deadStore([['ifood', 'a'], ['ifood', 'b']]);
        $dispatcher = new FakeDispatcher([0]);
        $r = (new DeadLetterReplayer($store, $dispatcher))->replay('ifood', null, 10);

        self::assertSame([2, 1], [$r['deferred'], $dispatcher->calls]);
        self::assertCount(2, $store->dead(null, null, 10));
        self::assertSame(WebhookConsumer::MAX_ATTEMPTS, $store->rows['ifood:a']['attempts']);
    }

    public function testStillRefusedStaysDeadWithTheNewErrorAndProviderFilterApplies(): void
    {
        $store = $this->deadStore([['uber', 'u'], ['ifood', 'i']]);
        $r = (new DeadLetterReplayer($store, new FakeDispatcher([404], 'Store not found')))->replay('uber', null, 10);

        self::assertSame([1, 1], [$r['read'], $r['dead']]);
        self::assertSame('Store not found', $store->rows['uber:u']['error']);
        self::assertSame(WebhookConsumer::MAX_ATTEMPTS + 1, $store->rows['uber:u']['attempts']);
        self::assertNotNull($store->rows['uber:u']['payload'], 'payload kept for the next replay');
        self::assertSame('Invalid signature', $store->rows['ifood:i']['error'], 'other provider untouched');
    }

    public function testDryRunAndRowsWithoutPayload(): void
    {
        $store = $this->deadStore([['ifood', 'a']]);
        $store->rows['ifood:b'] = ['status' => 'dead', 'error' => 'x', 'payload' => null, 'attempts' => 10];
        $dispatcher = new FakeDispatcher([]);
        $r = (new DeadLetterReplayer($store, $dispatcher))->replay(null, null, 10, true);

        self::assertSame([2, 1, 1, 0], [$r['read'], $r['dry'], $r['invalid'], $dispatcher->calls]);
        self::assertCount(2, $store->dead(null, null, 10));
    }
}
