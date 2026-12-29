<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Service\WebhookInbox\WebhookEvent;
use ControleOnline\Service\WebhookInbox\WebhookInboxReplayer;
use ControleOnline\Service\WebhookInbox\WebhookReceiver;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/InMemoryWebhookInbox.php';

/**
 * One case per child of #455 (#487 iFood, #488 Mercado Livre, #489 99Food, #490 Uber, #491 WhatsApp,
 * #492 GitHub, #493 Asaas, #494 Clicksign): the provider delivery hits webhook.controleonline.com,
 * is stored, read through the read API and replayed to the same path on the API with the body and
 * the signature headers untouched, then consolidated.
 */
final class WebhookProvidersEndToEndTest extends TestCase
{
    private const TOKEN = 'e2e-token-0123456789abcdef0123456789abcdef';
    private const INBOX = 'https://webhook.controleonline.com';
    private const API = 'https://api.controleonline.com';

    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_INBOX_TOKEN'], $_ENV['WHATSAPP_CLOUD_VERIFY_TOKEN']);
    }

    /** @return iterable<string, array{string, string, string, array<string, string>, string, int}> */
    public static function providers(): iterable
    {
        yield '#487 iFood' => ['ifood', '/webhook/ifood', '{"id":"e1","code":"PLC","orderId":"o1"}', ['HTTP_X_IFOOD_SIGNATURE' => 'ifood-hmac'], 'x-ifood-signature', 202];
        yield '#488 Mercado Livre' => ['mercadolivre', '/oauth/mercadolivre/notifications', '{"_id":"n1","topic":"orders_v2","resource":"/orders/1","user_id":7}', [], '', 200];
        yield '#488 Mercado Livre tenant' => ['mercadolivre', '/erp.example.com/oauth/mercadolivre/notifications', '{"_id":"n2","topic":"items","resource":"/items/MLB1","user_id":7}', [], '', 200];
        yield '#489 99Food' => ['99food', '/webhook/99food', '{"type":"orderNew","data":{"order_id":"9"}}', ['HTTP_X_99FOOD_SIGNATURE' => '99-sign'], 'x-99food-signature', 200];
        yield '#490 Uber' => ['uber', '/webhook/uber', '{"event_id":"u1","event_type":"orders.notification"}', ['HTTP_X_UBER_SIGNATURE' => 'uber-hmac'], 'x-uber-signature', 200];
        yield '#491 WhatsApp Cloud' => ['whatsapp', '/webhook/whatsapp-cloud', '{"object":"whatsapp_business_account","entry":[]}', ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=meta'], 'x-hub-signature-256', 200];
        yield '#491 WhatsApp' => ['whatsapp', '/webhook/whatsapp', '{"event":"message"}', [], '', 200];
        yield '#492 GitHub' => ['github', '/webhook/github', '{"action":"opened"}', ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=gh', 'HTTP_X_GITHUB_DELIVERY' => 'd-1', 'HTTP_X_GITHUB_EVENT' => 'issues'], 'x-github-delivery', 200];
        yield '#492 GitHub legacy' => ['github', '/github/webhook', '{"action":"closed"}', ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=gh2'], 'x-hub-signature-256', 200];
        yield '#493 Asaas' => ['asaas', '/webhook/asaas/return/15', '{"event":"PAYMENT_RECEIVED","payment":{"id":"pay_1"}}', ['HTTP_ASAAS_ACCESS_TOKEN' => 'asaas-secret'], 'asaas-access-token', 202];
        yield '#494 Clicksign' => ['clicksign', '/webhook/clicksign', '{"event":{"name":"sign"}}', ['HTTP_CONTENT_HMAC' => 'sha256=cs'], 'content-hmac', 200];
    }

    /** @param array<string, string> $server */
    #[DataProvider('providers')]
    public function testDeliveryIsStoredReplayedToTheSameHandlerAndConsolidated(string $integration, string $path, string $body, array $server, string $signatureHeader, int $status): void
    {
        $_ENV['WEBHOOK_INBOX_TOKEN'] = self::TOKEN;
        $store = new InMemoryWebhookInbox();
        $receiver = new WebhookReceiver($store);

        $received = $receiver->receive(Request::create(self::INBOX . $path, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], $body));
        self::assertSame($status, $received->getStatusCode());
        $id = json_decode((string) $received->getContent(), true)['id'];

        /** @var list<RequestInterface> $apiCalls */
        $apiCalls = [];
        $handler = static function (RequestInterface $request) use ($receiver, &$apiCalls): mixed {
            $url = (string) $request->getUri();
            if (str_starts_with($url, self::INBOX)) {
                $response = $receiver->api(Request::create($url, $request->getMethod(), [], [], [], [
                    'HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization'),
                ], (string) $request->getBody()));

                return Create::promiseFor(new PsrResponse($response->getStatusCode(), [], (string) $response->getContent()));
            }
            $apiCalls[] = $request;

            return Create::promiseFor(new PsrResponse(200, [], '{}'));
        };

        $result = (new WebhookInboxReplayer(new Client(['handler' => $handler])))->replay($integration, self::INBOX, self::TOKEN, self::API);

        self::assertSame(['read' => 1, 'consolidated' => 1, 'failed' => 0, 'deferred' => 0, 'inbox_errors' => 0], $result);
        self::assertCount(1, $apiCalls);
        self::assertSame(self::API . $path, (string) $apiCalls[0]->getUri());
        self::assertSame('POST', $apiCalls[0]->getMethod());
        self::assertSame($body, (string) $apiCalls[0]->getBody());
        if ($signatureHeader !== '') {
            self::assertNotSame('', $apiCalls[0]->getHeaderLine($signatureHeader), $signatureHeader . ' reaches the handler');
        }
        self::assertSame(WebhookEvent::STATUS_CONSOLIDATED, $store->documents[$integration][$id]['status']);
    }

    public function testWhatsAppMetaHandshakeOnTheReceiver(): void
    {
        $receiver = new WebhookReceiver(new InMemoryWebhookInbox());
        $verify = static fn (string $token): ?\Symfony\Component\HttpFoundation\Response => $receiver->receive(
            Request::create(self::INBOX . '/webhook/whatsapp-cloud?hub.mode=subscribe&hub.verify_token=' . $token . '&hub.challenge=12345', 'GET'),
        );

        self::assertNull($verify('any'), 'without the env the regular handler answers');

        $_ENV['WHATSAPP_CLOUD_VERIFY_TOKEN'] = 'meta-verify';
        $ok = $verify('meta-verify');
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('12345', $ok->getContent());
        self::assertSame(403, $verify('wrong')->getStatusCode());
    }
}
