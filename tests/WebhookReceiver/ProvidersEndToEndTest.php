<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookReceiver;

use ControleOnline\Integration\Tests\Service\WebhookWorker\MemConsolidation;
use ControleOnline\Integration\Tests\Service\WebhookWorker\MemQueue;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WebhookReceiver\Receiver;

require_once __DIR__ . '/../../webhook-receiver/src/Receiver.php';
require_once __DIR__ . '/../Service/WebhookWorker/WebhookConsumerTest.php';

/**
 * One case per provider (api-platform-integration#455, coverage of the closed #487–#494):
 * provider ─POST─> webhook-receiver ─> queue (Firestore document) ─> webhooks:consume ─> current handler.
 *
 * The fake kernel stands in for the API handler of each route and checks what the real one checks
 * (HMAC of the raw body, Asaas token, Mercado Livre appDomain): it proves the stored delivery reaches
 * the handler byte for byte, with the signature headers intact, on the API host.
 */
final class ProvidersEndToEndTest extends TestCase
{
    private const API = 'https://api.controleonline.com';
    private const SECRET = 'tenant-or-app-secret';

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>, 4: string, 5: int}>
     *  path, query, provider, headers, body, status answered by the handler
     */
    public static function providers(): array
    {
        $json = static fn (array $v): string => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ifood = $json(['code' => 'PLC', 'orderId' => 'ifood-1', 'merchantId' => 'm-1', 'fullCode' => 'PLACED']);
        $food99 = $json(['type' => 'orderNew', 'data' => ['order_id' => 99, 'order_info' => ['shop' => ['shop_id' => 'S1']]]]);
        $ml = $json(['resource' => '/orders/2000001', 'user_id' => 123, 'topic' => 'orders_v2', 'application_id' => 1, 'attempts' => 1]);
        $uber = $json(['event_type' => 'orders.notification', 'meta' => ['resource_id' => 'u-1', 'user_id' => 's-1']]);
        $whats = $json(['event' => 'messages.upsert', 'data' => ['text' => 'olá, pedido 12 ✅']]);
        $cloud = $json(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W1', 'changes' => [['field' => 'messages']]]]]);
        $github = $json(['action' => 'opened', 'issue' => ['number' => 455]]);
        $asaas = $json(['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1', 'value' => 10.5]]);
        $clicksign = $json(['event' => ['name' => 'sign'], 'document' => ['key' => 'doc-1']]);
        $hmac = static fn (string $body): string => hash_hmac('sha256', $body, self::SECRET);

        return [
            'iFood' => ['/webhook/ifood', '', 'ifood', ['x-ifood-signature' => $hmac($ifood), 'content-type' => 'application/json'], $ifood, 202],
            '99Food' => ['/webhook/99food', '', 'food99', ['didi-header-sign' => $hmac($food99), 'content-type' => 'application/json'], $food99, 200],
            'Mercado Livre' => ['/oauth/mercadolivre/notifications', '', 'mercadolivre', ['content-type' => 'application/json'], $ml, 200],
            'Mercado Livre /{appDomain}/' => ['/erp.jaguncos.com.br/oauth/mercadolivre/notifications', '', 'mercadolivre', ['content-type' => 'application/json'], $ml, 200],
            'Uber' => ['/webhook/uber', '', 'uber', ['x-uber-signature' => $hmac($uber), 'content-type' => 'application/json'], $uber, 200],
            'WhatsApp' => ['/webhook/whatsapp', '', 'whatsapp', ['authorization' => 'Bearer gateway', 'content-type' => 'application/json'], $whats, 202],
            'WhatsApp Cloud' => ['/webhook/whatsapp-cloud', '', 'whatsapp_cloud', ['x-hub-signature-256' => 'sha256=' . $hmac($cloud), 'content-type' => 'application/json'], $cloud, 200],
            'GitHub' => ['/webhook/github', '', 'github', ['x-hub-signature-256' => 'sha256=' . $hmac($github), 'x-github-event' => 'issues', 'x-github-delivery' => 'd-1'], $github, 200],
            'Asaas' => ['/webhook/asaas/return/42', '', 'asaas', ['asaas-access-token' => self::SECRET, 'content-type' => 'application/json'], $asaas, 202],
            'Clicksign' => ['/webhook/clicksign', 'company=7', 'clicksign', ['content-hmac' => 'sha256=' . $hmac($clicksign), 'content-type' => 'application/json'], $clicksign, 202],
        ];
    }

    #[DataProvider('providers')]
    public function testDeliveryReachesTheHandlerAndIsConsolidated(string $path, string $query, string $provider, array $headers, string $body, int $handlerStatus): void
    {
        $queue = new MemQueue([]);
        $receiver = $this->receiver($queue);

        [$status, $answer] = $receiver->handle('POST', $path, $query, $headers + ['host' => 'webhook.controleonline.com', 'x-forwarded-for' => '1.2.3.4'], $body);
        self::assertContains($status, [200, 202], 'the provider gets 2xx at once');
        self::assertCount(1, $queue->events);
        self::assertSame($provider, $queue->events[0]['provider']);

        $kernel = new ProviderHandlers($handlerStatus);
        $store = new MemConsolidation();
        $r = (new WebhookConsumer($queue, new KernelWebhookDispatcher($kernel, self::API), $store))->run(10);

        self::assertSame(1, $r['done'], 'processed by the handler');
        self::assertSame([], $queue->events, 'Firebase stays empty');
        self::assertSame('done', $store->rows[$provider . ':' . $answer['id']]['status']);

        $request = $kernel->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('api.controleonline.com', $request->getHost(), 'tenant resolution sees the API host');
        self::assertSame($path, $request->getPathInfo());
        self::assertSame($query, (string) $request->server->get('QUERY_STRING'));
        self::assertSame($body, $request->getContent(), 'byte for byte');
        foreach ($headers as $name => $value) {
            self::assertSame($value, $request->headers->get($name), "header $name preserved");
        }
        self::assertNull($request->headers->get('x-forwarded-for'), 'proxy headers are not replayed');
        self::assertSame($answer['id'], $request->headers->get(KernelWebhookDispatcher::REPLAY_HEADER));
    }

    #[DataProvider('providers')]
    public function testForgedDeliveryIsRefusedByTheHandlerAndNeverProcessed(string $path, string $query, string $provider, array $headers, string $body, int $handlerStatus): void
    {
        if ($provider === 'mercadolivre' || $provider === 'whatsapp') {
            self::assertTrue(true, 'no body signature on this provider (Mercado Livre re-fetches the resource; the gateway route is authenticated)');

            return;
        }
        $queue = new MemQueue([]);
        // Per-tenant secrets are not known by the receiver: it stores, the handler refuses.
        // Asaas authenticates with a token header instead of a body signature.
        $provider === 'asaas'
            ? $this->receiver($queue)->handle('POST', $path, $query, ['asaas-access-token' => 'stolen'] + $headers, $body)
            : $this->receiver($queue)->handle('POST', $path, $query, $headers, $body . ' ');
        $kernel = new ProviderHandlers($handlerStatus);
        $store = new MemConsolidation();
        $consumer = new WebhookConsumer($queue, new KernelWebhookDispatcher($kernel, self::API), $store);

        $r = $consumer->run(10);
        self::assertSame(1, $r['failed']);
        self::assertSame(401, $queue->events[0]['lastStatus']);

        $queue->events[0]['attempts'] = WebhookConsumer::MAX_ATTEMPTS - 1;
        unset($queue->events[0]['lastAttemptAt']);
        self::assertSame(1, $consumer->run(10)['dead']);
        self::assertSame([], $queue->events);
        self::assertSame('dead', current($store->rows)['status'], 'kept in the central database for webhooks:replay-dead');
    }

    private function receiver(MemQueue $queue): Receiver
    {
        return new Receiver(
            static function (string $provider, string $id, array $document) use ($queue): void {
                $queue->events[] = ['provider' => $provider, 'id' => $id] + $document;
            },
            static fn (string $name): string => '',
        );
    }
}

/** Contract of each API handler route, as far as the delivery is concerned (signature, token, path). */
final class ProviderHandlers implements HttpKernelInterface
{
    /** @var list<Request> */
    public array $requests = [];

    public function __construct(private readonly int $okStatus)
    {
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $this->requests[] = $request;
        $body = $request->getContent();
        $hmac = hash_hmac('sha256', $body, 'tenant-or-app-secret');
        $path = $request->getPathInfo();

        $valid = match (true) {
            $path === '/webhook/ifood' => hash_equals($hmac, (string) $request->headers->get('x-ifood-signature')),
            $path === '/webhook/99food' => hash_equals($hmac, (string) $request->headers->get('didi-header-sign')),
            $path === '/webhook/uber' => hash_equals($hmac, (string) $request->headers->get('x-uber-signature')),
            $path === '/webhook/whatsapp-cloud', $path === '/webhook/github' => hash_equals('sha256=' . $hmac, (string) $request->headers->get('x-hub-signature-256')),
            $path === '/webhook/clicksign' => hash_equals('sha256=' . $hmac, (string) $request->headers->get('content-hmac')),
            $path === '/webhook/whatsapp' => $request->headers->get('authorization') === 'Bearer gateway',
            (bool) preg_match('#^/webhook/asaas/return/\d+$#', $path) => $request->headers->get('asaas-access-token') === 'tenant-or-app-secret' && json_decode($body, true) !== null,
            (bool) preg_match('#^(/[^/]+)?/oauth/mercadolivre/notifications$#', $path) => isset(json_decode($body, true)['resource']),
            default => null,
        };

        return match ($valid) {
            null => new Response('route not found', 404),
            false => new Response('Invalid signature', 401),
            true => new Response('{"accepted":true}', $this->okStatus),
        };
    }
}
