<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Service\WebhookInbox\WebhookEvent;
use ControleOnline\Service\WebhookInbox\WebhookInboxReplayer;
use ControleOnline\Service\WebhookInbox\WebhookReceiver;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/** Worker replay of stored webhooks to the API handlers (api-platform-integration#486). */
final class WebhookInboxReplayerTest extends TestCase
{
    private array $history = [];

    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_INBOX_TOKEN'], $_ENV['WEBHOOK_RECEIPT_DIR']);
    }

    public function testReplaysByteForByteAndConsolidatesOn2xx(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $events = ['events' => [
            ['id' => $a, 'method' => 'POST', 'path' => '/webhook/ifood', 'query' => 'x=1', 'headers' => ['x-ifood-signature' => 'sig', 'content-type' => 'application/json'], 'body' => '{"code":"PLC"}', 'bodyEncoding' => 'raw'],
            ['id' => $b, 'method' => 'POST', 'path' => '/webhook/ifood', 'query' => '', 'headers' => [], 'body' => '{"code":"bad"}', 'bodyEncoding' => 'raw'],
        ]];
        $replayer = $this->replayer([
            new Response(200, [], json_encode($events)),
            new Response(202, [], '{}'),               // API accepted event a
            new Response(200, [], '{"ok":true}'),      // consolidate a
            new Response(401, [], 'Invalid signature'), // API rejected event b
            new Response(200, [], '{"ok":true}'),      // failure b
        ]);

        $result = $replayer->replay('ifood', 'https://webhook.controleonline.com/', 'tok', 'https://api.controleonline.com', 20);

        self::assertSame(['read' => 2, 'consolidated' => 1, 'failed' => 1, 'deferred' => 0, 'inbox_errors' => 0], $result);
        $read = $this->history[0]['request'];
        self::assertSame('https://webhook.controleonline.com/webhook-inbox/ifood/events?limit=20', (string) $read->getUri());
        self::assertSame('Bearer tok', $read->getHeaderLine('Authorization'));

        $replay = $this->history[1]['request'];
        self::assertSame('https://api.controleonline.com/webhook/ifood?x=1', (string) $replay->getUri());
        self::assertSame('{"code":"PLC"}', (string) $replay->getBody());
        self::assertSame('sig', $replay->getHeaderLine('x-ifood-signature'));
        self::assertSame($a, $replay->getHeaderLine(WebhookInboxReplayer::REPLAY_HEADER));
        self::assertSame('', $replay->getHeaderLine('Authorization'), 'inbox token never leaks to the handler');

        self::assertSame("https://webhook.controleonline.com/webhook-inbox/ifood/events/$a/consolidate", (string) $this->history[2]['request']->getUri());
        $failure = $this->history[4]['request'];
        self::assertSame("https://webhook.controleonline.com/webhook-inbox/ifood/events/$b/failure", (string) $failure->getUri());
        self::assertSame(['status' => 401, 'error' => 'Invalid signature'], json_decode((string) $failure->getBody(), true));
    }

    public function testApiUnreachableStopsTheRoundWithoutReportingAnything(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $replayer = $this->replayer([
            new Response(200, [], json_encode(['events' => [['id' => $a, 'path' => '/webhook/uber', 'body' => '{}'], ['id' => $b, 'path' => '/webhook/uber', 'body' => '{}']]])),
            new ConnectException('Connection refused', new Request('POST', 'https://api.controleonline.com/webhook/uber')),
        ]);

        self::assertSame(['read' => 2, 'consolidated' => 0, 'failed' => 0, 'deferred' => 2, 'inbox_errors' => 0], $replayer->replay('uber', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com'));
        // [0] inbox read, [1] replay of a that failed to connect; b is not even tried, no /failure call.
        self::assertCount(2, $this->history);
    }

    /** QA #486: an outage longer than MAX_ATTEMPTS cron runs must not kill the events. */
    public function testLongOutageKeepsEventsPendingUntilTheApiComesBack(): void
    {
        $_ENV['WEBHOOK_INBOX_TOKEN'] = $token = str_repeat('t', 40);
        $_ENV['WEBHOOK_RECEIPT_DIR'] = sys_get_temp_dir() . '/webhook-receipt-replay-test-' . getmypid();
        $store = new InMemoryWebhookInbox();
        $receiver = new WebhookReceiver($store);
        foreach (['{"order":1}', '{"order":2}'] as $body) {
            $receiver->receive(SymfonyRequest::create('https://webhook.controleonline.com/webhook/ifood', 'POST', [], [], [], [], $body));
        }
        $down = [
            static fn (): never => throw new ConnectException('Connection refused', new Request('POST', 'https://api.controleonline.com/webhook/ifood')),
            static fn (): Response => new Response(502, [], 'Bad Gateway'),
            static fn (): Response => new Response(503, [], 'Service Unavailable'),
            static fn (): Response => new Response(500, [], 'SQLSTATE[HY000] [2002] Connection refused'),
        ];

        for ($run = 0; $run < WebhookReceiver::MAX_ATTEMPTS * 2; ++$run) {
            $r = $this->replayAgainst($receiver, $token, $down[$run % count($down)]);
            self::assertSame(0, $r['failed'] + $r['consolidated'], "run $run");
        }
        foreach ($store->documents['ifood'] as $document) {
            self::assertSame(WebhookEvent::STATUS_PENDING, $document['status']);
            self::assertSame(0, $document['attempts']);
        }

        $r = $this->replayAgainst($receiver, $token, static fn (): Response => new Response(202, [], '{}'));
        self::assertSame(['read' => 2, 'consolidated' => 2, 'failed' => 0, 'deferred' => 0, 'inbox_errors' => 0], $r);
        foreach ($store->documents['ifood'] as $document) {
            self::assertSame(WebhookEvent::STATUS_CONSOLIDATED, $document['status']);
        }
    }

    public function testHandler500CountsOnlyWhenTheApiIsOtherwiseHealthy(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $events = new Response(200, [], json_encode(['events' => [['id' => $a, 'path' => '/webhook/ifood', 'body' => '{}'], ['id' => $b, 'path' => '/webhook/ifood', 'body' => '{}']]]));

        $replayer = $this->replayer([clone $events, new Response(500, [], 'boom'), new Response(500, [], 'boom')]);
        self::assertSame(['read' => 2, 'consolidated' => 0, 'failed' => 0, 'deferred' => 2, 'inbox_errors' => 0], $replayer->replay('ifood', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com'));

        $replayer = $this->replayer([clone $events, new Response(500, [], 'boom'), new Response(200, [], '{}'), new Response(200, [], '{}'), new Response(200, [], '{}')]);
        self::assertSame(['read' => 2, 'consolidated' => 1, 'failed' => 1, 'deferred' => 0, 'inbox_errors' => 0], $replayer->replay('ifood', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com'));
        // [0] read, [1] a=500, [2] b=200, [3] consolidate b, [4] failure a (after the healthy proof)
        self::assertStringEndsWith("/events/$a/failure", (string) $this->history[4]['request']->getUri());
        self::assertSame(500, json_decode((string) $this->history[4]['request']->getBody(), true)['status']);
    }

    public function testInboxWriteErrorIsNotCountedAsConsolidated(): void
    {
        $a = str_repeat('a', 64);
        $replayer = $this->replayer([
            new Response(200, [], json_encode(['events' => [['id' => $a, 'path' => '/webhook/ifood', 'body' => '{}']]])),
            new Response(200, [], '{}'),
            new Response(503, [], '{"error":"store unavailable"}'),
        ]);

        self::assertSame(['read' => 1, 'consolidated' => 0, 'failed' => 0, 'deferred' => 0, 'inbox_errors' => 1], $replayer->replay('ifood', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com'));
    }

    public function testRefusesToReplayIntoTheReceiverItself(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->replayer([])->replay('ifood', 'https://webhook.controleonline.com', 't', 'https://webhook.controleonline.com');
    }

    public function testInboxUnavailableThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->replayer([new Response(503)])->replay('github', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com');
    }

    /**
     * One cron run wired end to end: inbox calls go to the real WebhookReceiver (in-memory store), the
     * replay to the API is answered by $api.
     */
    private function replayAgainst(WebhookReceiver $receiver, string $token, \Closure $api): array
    {
        $handler = static function (Request $request) use ($receiver, $api) {
            try {
                if ($request->getUri()->getHost() !== 'webhook.controleonline.com') {
                    return Create::promiseFor($api());
                }
                $symfony = SymfonyRequest::create((string) $request->getUri(), $request->getMethod(), [], [], [], ['HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization')], (string) $request->getBody());
                $answer = $receiver->api($symfony);

                return Create::promiseFor(new Response($answer->getStatusCode(), [], (string) $answer->getContent()));
            } catch (\Throwable $exception) {
                return Create::rejectionFor($exception);
            }
        };

        return (new WebhookInboxReplayer(new Client(['handler' => HandlerStack::create($handler)])))
            ->replay('ifood', 'https://webhook.controleonline.com', $token, 'https://api.controleonline.com');
    }

    private function replayer(array $responses): WebhookInboxReplayer
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new WebhookInboxReplayer(new Client(['handler' => $stack]));
    }
}
