<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookReceiver;

use ControleOnline\Integration\Tests\Service\WebhookWorker\MemConsolidation;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WebhookReceiver\Receiver;

require_once __DIR__ . '/FakeCloud.php';
require_once __DIR__ . '/../Service/WebhookWorker/WebhookConsumerTest.php';

/**
 * One case per provider (api-platform-integration#455, coverage of the closed #487–#494):
 * provider ─POST─> webhook-receiver ─> Firestore ─> webhook-worker ─> API batch ─> current handler.
 *
 * The fake kernel stands in for the API handler of each route and checks what the real one checks
 * (HMAC of the raw body, Asaas token, Mercado Livre appDomain): it proves the stored delivery reaches
 * the handler byte for byte, with the signature headers intact, on the API host. The real GitHub handler
 * (CaptureController::github) is covered by tests/Controller/Webhook/GithubWebhookSignatureTest.php and the real
 * Clicksign handler (ClickSignController) by tests/Controller/ClickSign/ClickSignWebhookSignatureTest.php.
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
            'GitHub legacy' => ['/github/webhook', '', 'github', ['x-hub-signature-256' => 'sha256=' . $hmac($github), 'x-github-event' => 'issues', 'x-github-delivery' => 'd-2'], $github, 200],
            'GitHub OAuth app' => ['/oauth/github/notifications', '', 'github', ['x-hub-signature-256' => 'sha256=' . $hmac($github), 'x-github-event' => 'issues', 'x-github-delivery' => 'd-3'], $github, 200],
            'Asaas' => ['/webhook/asaas/return/42', '', 'asaas', ['asaas-access-token' => self::SECRET, 'content-type' => 'application/json'], $asaas, 202],
            'Clicksign' => ['/webhook/clicksign', 'company=7', 'clicksign', ['content-hmac' => 'sha256=' . $hmac($clicksign), 'content-type' => 'application/json'], $clicksign, 202],
        ];
    }

    #[DataProvider('providers')]
    public function testDeliveryReachesTheHandlerAndIsConsolidated(string $path, string $query, string $provider, array $headers, string $body, int $handlerStatus): void
    {
        $kernel = new ProviderHandlers($handlerStatus);
        $store = new MemConsolidation();
        $cloud = new FakeCloud($kernel, $store);
        $receiver = $this->receiver($cloud);

        [$status, $answer] = $receiver->handle('POST', $path, $query, $headers + ['host' => 'webhook.controleonline.com', 'x-forwarded-for' => '1.2.3.4'], $body);
        self::assertContains($status, [200, 202], 'the provider gets 2xx at once');
        self::assertSame([$provider . '/' . $answer['id']], array_keys($cloud->documents));

        // The Firebase trigger announces the event.
        $summary = $cloud->worker()->one($provider, $answer['id']);
        self::assertSame(1, $summary['deleted'], 'processed by the handler');
        self::assertSame([], $cloud->documents, 'Firebase stays empty');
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
        if ($provider === 'github' || $provider === 'clicksign') {
            // Global secret known by the receiver (#492, #494): the forged delivery never reaches Firestore.
            $cloud = new FakeCloud(new ProviderHandlers($handlerStatus), new MemConsolidation());
            self::assertSame(401, $this->receiver($cloud)->handle('POST', $path, $query, $headers, $body . ' ')[0]);
            self::assertSame([], $cloud->documents);

            return;
        }
        // Per-tenant secrets are not known by the receiver: it stores, the handler refuses.
        // Asaas authenticates with a token header instead of a body signature.
        $kernel = new ProviderHandlers($handlerStatus);
        $store = new MemConsolidation();
        $cloud = new FakeCloud($kernel, $store);
        $provider === 'asaas'
            ? $this->receiver($cloud)->handle('POST', $path, $query, ['asaas-access-token' => 'stolen'] + $headers, $body)
            : $this->receiver($cloud)->handle('POST', $path, $query, $headers, $body . ' ');

        $summary = $cloud->worker()->drain();
        self::assertSame(1, $summary['retry']);
        $key = array_key_first($cloud->documents);
        self::assertSame('401', $cloud->documents[$key]['lastStatus']['integerValue']);

        $cloud->documents[$key]['attempts'] = ['integerValue' => (string) (WebhookConsumer::MAX_ATTEMPTS - 1)];
        unset($cloud->documents[$key]['lastAttemptAt']);
        self::assertSame(1, $cloud->worker()->drain()['deleted']);
        self::assertSame([], $cloud->documents);
        self::assertSame('dead', current($store->rows)['status'], 'kept in the central database for webhooks:replay-dead');
    }

    private function receiver(FakeCloud $cloud): Receiver
    {
        // Only GitHub and Clicksign have a global secret here: without it the receiver refuses them (#492, #494).
        return new Receiver($cloud->write(...), static fn (string $name): string => in_array($name, ['WEBHOOK_SECRET_GITHUB', 'WEBHOOK_SECRET_CLICKSIGN'], true) ? self::SECRET : '');
    }
}

/**
 * Contract of each API handler route, as far as the delivery is concerned (signature, token, path).
 * GitHub mirrors CaptureController::github: HMAC of X-Hub-Signature-256 with WEBHOOK_SECRET_GITHUB, 401 otherwise.
 * Clicksign mirrors ClickSignController: no user token, "sha256=" HMAC of Content-Hmac with WEBHOOK_SECRET_CLICKSIGN
 * (same value as the receiver), 401 otherwise, 202 when queued.
 */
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
            $path === '/webhook/whatsapp-cloud', (bool) preg_match('#^/(webhook/github|github/webhook|oauth/github/notifications)$#', $path) => hash_equals('sha256=' . $hmac, (string) $request->headers->get('x-hub-signature-256')),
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
