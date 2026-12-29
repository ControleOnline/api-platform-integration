<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Service\WebhookInbox\FirestoreWebhookInbox;
use ControleOnline\Service\WebhookInbox\WebhookEvent;
use ControleOnline\Service\WebhookInbox\WebhookInboxException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Firestore REST inbox, one project per integration (api-platform-integration#486). */
final class FirestoreWebhookInboxTest extends TestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    public function testStoreCreatesDocumentInTheProjectOfTheIntegration(): void
    {
        $inbox = $this->inbox([new Response(200, [], '{}')]);
        $event = new WebhookEvent('ifood', 'POST', '/webhook/ifood', '', ['x-ifood-signature' => 'sig'], '{"a":1}', 1767000000);

        self::assertSame($event->key(), $inbox->store($event));

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://firestore.googleapis.com/v1/projects/co-webhook-ifood/databases/%28default%29/documents/integration?documentId=' . $event->key(),
            (string) $request->getUri(),
        );
        self::assertSame('Bearer token-ifood', $request->getHeaderLine('Authorization'));
        $fields = json_decode((string) $request->getBody(), true)['fields'];
        self::assertSame(['stringValue' => '{"a":1}'], $fields['body']);
        self::assertSame(['stringValue' => 'pending'], $fields['status']);
        self::assertSame(['integerValue' => '0'], $fields['attempts']);
        self::assertSame('sig', $fields['headers']['mapValue']['fields']['x-ifood-signature']['stringValue']);
        self::assertStringStartsWith('2025-12-29T', $fields['receivedAt']['timestampValue']);
    }

    public function testDuplicateIsNotAnError(): void
    {
        $inbox = $this->inbox([new Response(409, [], '{"error":{"status":"ALREADY_EXISTS"}}')]);
        $event = new WebhookEvent('github', 'POST', '/webhook/github', '', [], '{}', 1);

        self::assertSame($event->key(), $inbox->store($event));
    }

    public function testFirestoreErrorThrowsSoTheReceiverAnswers503(): void
    {
        $this->expectException(WebhookInboxException::class);
        $this->inbox([new Response(500)])->store(new WebhookEvent('uber', 'POST', '/webhook/uber', '', [], '{}', 1));
    }

    public function testUnconfiguredIntegrationThrows(): void
    {
        $this->expectException(WebhookInboxException::class);
        $inbox = new FirestoreWebhookInbox(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            static fn (): array => ['project' => '', 'database' => '(default)', 'credentials' => null],
            static fn (): string => 't',
        );
        $inbox->store(new WebhookEvent('asaas', 'POST', '/webhook/asaas/return/1', '', [], '{}', 1));
    }

    public function testPendingFallsBackWithoutCompositeIndexAndSortsOldestFirst(): void
    {
        $rows = json_encode([
            ['document' => ['name' => 'projects/p/databases/(default)/documents/integration/' . str_repeat('b', 64), 'fields' => [
                'status' => ['stringValue' => 'pending'], 'receivedAt' => ['timestampValue' => '2026-12-28T10:00:05.000000Z'], 'body' => ['stringValue' => 'B'],
            ]]],
            ['document' => ['name' => 'projects/p/databases/(default)/documents/integration/' . str_repeat('a', 64), 'fields' => [
                'status' => ['stringValue' => 'pending'], 'receivedAt' => ['timestampValue' => '2026-12-28T10:00:01.000000Z'], 'body' => ['stringValue' => 'A'],
                'headers' => ['mapValue' => ['fields' => ['x' => ['stringValue' => 'y']]]], 'attempts' => ['integerValue' => '2'],
            ]]],
            ['readTime' => '2026-12-28T10:00:06Z'],
        ]);
        $inbox = $this->inbox([new Response(400, [], '{"error":{"status":"FAILED_PRECONDITION"}}'), new Response(200, [], $rows)]);

        $pending = $inbox->pending('mercadolivre', 50);

        self::assertSame(['A', 'B'], array_column($pending, 'body'));
        self::assertSame(str_repeat('a', 64), $pending[0]['id']);
        self::assertSame(['x' => 'y'], $pending[0]['headers']);
        self::assertSame(2, $pending[0]['attempts']);
        self::assertArrayHasKey('orderBy', json_decode((string) $this->history[0]['request']->getBody(), true)['structuredQuery']);
        self::assertArrayNotHasKey('orderBy', json_decode((string) $this->history[1]['request']->getBody(), true)['structuredQuery']);
    }

    public function testConsolidateOnlySetsExpiryWithFieldMask(): void
    {
        $inbox = $this->inbox([new Response(200, [], '{}')]);
        $id = str_repeat('c', 64);

        self::assertTrue($inbox->consolidate('whatsapp', $id, new \DateTimeImmutable('2027-01-04T00:00:00Z')));

        $request = $this->history[0]['request'];
        self::assertSame('PATCH', $request->getMethod());
        parse_str((string) $request->getUri()->getQuery(), $q);
        self::assertStringContainsString('updateMask.fieldPaths=status', urldecode((string) $request->getUri()->getQuery()));
        self::assertStringContainsString('updateMask.fieldPaths=expireAt', urldecode((string) $request->getUri()->getQuery()));
        self::assertStringContainsString('currentDocument.exists=true', (string) $request->getUri()->getQuery());
        $fields = json_decode((string) $request->getBody(), true)['fields'];
        self::assertSame('consolidated', $fields['status']['stringValue']);
        self::assertSame('2027-01-04T00:00:00.000000Z', $fields['expireAt']['timestampValue']);
    }

    public function testConsolidateMissingEventReturnsFalse(): void
    {
        self::assertFalse($this->inbox([new Response(404)])->consolidate('whatsapp', str_repeat('d', 64), new \DateTimeImmutable()));
    }

    public function testRecordFailureIncrementsAttemptsAndMarksDead(): void
    {
        $doc = json_encode(['fields' => ['attempts' => ['integerValue' => '9'], 'status' => ['stringValue' => 'pending']]]);
        $inbox = $this->inbox([new Response(200, [], $doc), new Response(200, [], '{}')]);

        self::assertTrue($inbox->recordFailure('ifood', str_repeat('e', 64), 401, 'Invalid signature', 10));

        $fields = json_decode((string) $this->history[1]['request']->getBody(), true)['fields'];
        self::assertSame('10', $fields['attempts']['integerValue']);
        self::assertSame('dead', $fields['status']['stringValue']);
        self::assertSame('401', $fields['lastStatus']['integerValue']);
    }

    public function testRecordFailureOfAnOutageDoesNotConsumeAnAttempt(): void
    {
        $doc = json_encode(['fields' => ['attempts' => ['integerValue' => '9'], 'status' => ['stringValue' => 'pending']]]);
        $inbox = $this->inbox([new Response(200, [], $doc), new Response(200, [], '{}')]);

        self::assertTrue($inbox->recordFailure('ifood', str_repeat('e', 64), 503, 'Service Unavailable', 10));

        $fields = json_decode((string) $this->history[1]['request']->getBody(), true)['fields'];
        self::assertSame('9', $fields['attempts']['integerValue']);
        self::assertSame('pending', $fields['status']['stringValue']);
        self::assertSame('503', $fields['lastStatus']['integerValue']);
    }

    public function testPurgeDeletesOnlyExpiredConsolidatedEvents(): void
    {
        $rows = json_encode([
            ['document' => ['name' => 'x/integration/' . str_repeat('1', 64), 'fields' => ['status' => ['stringValue' => 'consolidated']]]],
            ['document' => ['name' => 'x/integration/' . str_repeat('2', 64), 'fields' => ['status' => ['stringValue' => 'pending']]]],
        ]);
        $inbox = $this->inbox([new Response(200, [], $rows), new Response(200, [], '{}')]);

        self::assertSame(1, $inbox->purgeExpired('asaas', new \DateTimeImmutable('2026-12-28T12:00:00Z'), 100));

        $where = json_decode((string) $this->history[0]['request']->getBody(), true)['structuredQuery']['where']['fieldFilter'];
        self::assertSame('expireAt', $where['field']['fieldPath']);
        self::assertSame('LESS_THAN', $where['op']);
        self::assertSame('2026-12-28T12:00:00Z', $where['value']['timestampValue']);
        self::assertCount(2, $this->history);
        self::assertSame('DELETE', $this->history[1]['request']->getMethod());
        self::assertStringEndsWith('/integration/' . str_repeat('1', 64), (string) $this->history[1]['request']->getUri());
    }

    /** @param list<Response> $responses */
    private function inbox(array $responses): FirestoreWebhookInbox
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new FirestoreWebhookInbox(
            new Client(['handler' => $stack]),
            static fn (string $integration): array => [
                'project' => 'co-webhook-' . $integration,
                'database' => '(default)',
                'credentials' => ['client_email' => $integration . '@x', 'private_key' => 'k'],
            ],
            static fn (array $credentials): string => 'token-' . strstr($credentials['client_email'], '@', true),
        );
    }
}
