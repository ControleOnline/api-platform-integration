<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Service\WebhookInbox\WebhookInboxReplayer;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Worker replay of stored webhooks to the API handlers (api-platform-integration#486). */
final class WebhookInboxReplayerTest extends TestCase
{
    private array $history = [];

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

        self::assertSame(['read' => 2, 'consolidated' => 1, 'failed' => 1], $result);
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

    public function testApiDownKeepsEventPendingAsFailure(): void
    {
        $a = str_repeat('a', 64);
        $replayer = $this->replayer([
            new Response(200, [], json_encode(['events' => [['id' => $a, 'path' => '/webhook/uber', 'body' => '{}']]])),
            new ConnectException('Connection refused', new Request('POST', 'https://api.controleonline.com/webhook/uber')),
            new Response(200, [], '{"ok":true}'),
        ]);

        self::assertSame(['read' => 1, 'consolidated' => 0, 'failed' => 1], $replayer->replay('uber', 'https://webhook.controleonline.com', 't', 'https://api.controleonline.com'));
        // history: [0] inbox read, [1] replay that failed to connect, [2] failure report
        self::assertStringEndsWith('/failure', (string) $this->history[2]['request']->getUri());
        self::assertSame(0, json_decode((string) $this->history[2]['request']->getBody(), true)['status']);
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

    private function replayer(array $responses): WebhookInboxReplayer
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new WebhookInboxReplayer(new Client(['handler' => $stack]));
    }
}
