<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Listener\WebhookReceiverSubscriber;
use ControleOnline\Service\WebhookInbox\WebhookEvent;
use ControleOnline\Service\WebhookInbox\WebhookReceiver;
use ControleOnline\Service\WebhookInbox\WebhookRoutes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/InMemoryWebhookInbox.php';

/** Receiver of webhook.controleonline.com (api-platform-integration#486). */
final class WebhookReceiverTest extends TestCase
{
    private const TOKEN = 'test-token-0123456789abcdef0123456789abcdef';

    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_INBOX_TOKEN'], $_ENV['WEBHOOK_RECEIVER_MODE'], $_ENV['WEBHOOK_RECEIPT_DIR']);
    }

    public function testRouteTableCoversEveryProviderOfTheBlockAndNotN8n(): void
    {
        $cases = [
            '/webhook/ifood' => 'ifood',
            '/webhook/99food' => '99food',
            '/webhook/uber' => 'uber',
            '/webhook/whatsapp' => 'whatsapp',
            '/webhook/whatsapp-cloud' => 'whatsapp',
            '/webhook/github' => 'github',
            '/github/webhook' => 'github',
            '/oauth/github/notifications' => 'github',
            '/webhook/asaas/return/42' => 'asaas',
            '/webhook/clicksign' => 'clicksign',
            '/oauth/mercadolivre/notifications' => 'mercadolivre',
            '/erp.example.com/oauth/mercadolivre/notifications' => 'mercadolivre',
        ];
        foreach ($cases as $path => $integration) {
            self::assertSame($integration, WebhookRoutes::match('POST', $path), $path);
        }
        self::assertNull(WebhookRoutes::match('POST', '/webhook/N8N'));
        self::assertNull(WebhookRoutes::match('POST', '/webhook/transcription'));
        self::assertNull(WebhookRoutes::match('GET', '/webhook/whatsapp-cloud'), 'GET verify stays with the handler');
        self::assertNull(WebhookRoutes::match('GET', '/webhook/health/ifood'));
        self::assertNull(WebhookRoutes::match('POST', '/people'));
        self::assertSame(202, WebhookRoutes::acceptedStatus('ifood'));
        self::assertSame(200, WebhookRoutes::acceptedStatus('github'));
    }

    public function testStoresRawBodyAndSignatureHeadersAndAnswersFast(): void
    {
        $_ENV['WEBHOOK_RECEIPT_DIR'] = sys_get_temp_dir() . '/webhook-receipt-test-' . getmypid();
        $store = new InMemoryWebhookInbox();
        $request = $this->post('/webhook/ifood?x=1', '{"code":"PLC","orderId":"1"}', [
            'HTTP_X_IFOOD_SIGNATURE' => 'abc',
            'HTTP_COOKIE' => 'session=1',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
        ]);

        $response = (new WebhookReceiver($store))->receive($request);

        self::assertSame(202, $response->getStatusCode());
        $id = json_decode((string) $response->getContent(), true)['id'];
        $doc = $store->documents['ifood'][$id];
        self::assertSame('{"code":"PLC","orderId":"1"}', $doc['body']);
        self::assertSame('raw', $doc['bodyEncoding']);
        self::assertSame('/webhook/ifood', $doc['path']);
        self::assertSame('x=1', $doc['query']);
        self::assertSame('abc', $doc['headers']['x-ifood-signature']);
        self::assertArrayNotHasKey('cookie', $doc['headers']);
        self::assertArrayNotHasKey('x-forwarded-for', $doc['headers']);
        self::assertSame(WebhookEvent::STATUS_PENDING, $doc['status']);
    }

    public function testIdenticalRedeliveryIsStoredOnce(): void
    {
        $store = new InMemoryWebhookInbox();
        $receiver = new WebhookReceiver($store);
        $receiver->receive($this->post('/webhook/github', '{"a":1}'));
        $receiver->receive($this->post('/webhook/github', '{"a":1}'));
        $receiver->receive($this->post('/webhook/github', '{"a":2}'));

        self::assertCount(2, $store->documents['github']);
    }

    public function testStoreFailureAnswers503SoTheProviderRedelivers(): void
    {
        $store = new InMemoryWebhookInbox();
        $store->down = true;
        $response = (new WebhookReceiver($store))->receive($this->post('/webhook/uber', '{}'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
    }

    public function testBinaryBodyIsKeptLosslessly(): void
    {
        $store = new InMemoryWebhookInbox();
        $binary = "\xff\xfe\x00raw";
        $response = (new WebhookReceiver($store))->receive($this->post('/webhook/clicksign', $binary));
        $doc = $store->documents['clicksign'][json_decode((string) $response->getContent(), true)['id']];

        self::assertSame('base64', $doc['bodyEncoding']);
        self::assertSame($binary, WebhookEvent::bodyOf($doc));
    }

    public function testReadApiRequiresAStrongToken(): void
    {
        $receiver = new WebhookReceiver(new InMemoryWebhookInbox());
        self::assertSame(401, $receiver->api($this->api('GET', '/webhook-inbox/ifood/events', 'x'))->getStatusCode());

        $_ENV['WEBHOOK_INBOX_TOKEN'] = 'short';
        self::assertSame(401, $receiver->api($this->api('GET', '/webhook-inbox/ifood/events', 'short'))->getStatusCode());

        $_ENV['WEBHOOK_INBOX_TOKEN'] = self::TOKEN;
        self::assertSame(401, $receiver->api($this->api('GET', '/webhook-inbox/ifood/events', 'wrong'))->getStatusCode());
        self::assertSame(200, $receiver->api($this->api('GET', '/webhook-inbox/ifood/events', self::TOKEN))->getStatusCode());
        self::assertSame(404, $receiver->api($this->api('GET', '/webhook-inbox/n8n/events', self::TOKEN))->getStatusCode());
        self::assertNull($receiver->api($this->api('GET', '/people', self::TOKEN)));
    }

    public function testReadConsolidateAndPurgeNeverDeleteOnReadOrConsolidation(): void
    {
        $_ENV['WEBHOOK_INBOX_TOKEN'] = self::TOKEN;
        $store = new InMemoryWebhookInbox();
        $receiver = new WebhookReceiver($store);
        $id = json_decode((string) $receiver->receive($this->post('/webhook/asaas/return/7', '{"event":"PAYMENT_RECEIVED"}'))->getContent(), true)['id'];

        $list = json_decode((string) $receiver->api($this->api('GET', '/webhook-inbox/asaas/events', self::TOKEN))->getContent(), true);
        self::assertSame($id, $list['events'][0]['id']);
        self::assertArrayHasKey($id, $store->documents['asaas'], 'read does not delete');

        self::assertSame(200, $receiver->api($this->api('POST', "/webhook-inbox/asaas/events/$id/consolidate", self::TOKEN))->getStatusCode());
        self::assertSame(WebhookEvent::STATUS_CONSOLIDATED, $store->documents['asaas'][$id]['status']);
        self::assertGreaterThan(new \DateTimeImmutable('+6 days'), $store->documents['asaas'][$id]['expireAt']);

        $purge = json_decode((string) $receiver->api($this->api('POST', '/webhook-inbox/asaas/purge', self::TOKEN))->getContent(), true);
        self::assertSame(0, $purge['deleted'], 'not expired yet');
        self::assertSame(404, $receiver->api($this->api('POST', '/webhook-inbox/asaas/events/' . str_repeat('a', 64) . '/consolidate', self::TOKEN))->getStatusCode());
    }

    public function testFailureMarksDeadAfterMaxAttempts(): void
    {
        $_ENV['WEBHOOK_INBOX_TOKEN'] = self::TOKEN;
        $store = new InMemoryWebhookInbox();
        $receiver = new WebhookReceiver($store);
        $id = json_decode((string) $receiver->receive($this->post('/webhook/99food', '{}'))->getContent(), true)['id'];

        for ($i = 0; $i < WebhookReceiver::MAX_ATTEMPTS; ++$i) {
            $receiver->api($this->api('POST', "/webhook-inbox/99food/events/$id/failure", self::TOKEN, '{"status":401,"error":"Invalid signature"}'));
        }

        self::assertSame(WebhookEvent::STATUS_DEAD, $store->documents['99food'][$id]['status']);
        self::assertSame(401, $store->documents['99food'][$id]['lastStatus']);
        self::assertArrayHasKey($id, $store->documents['99food'], 'dead events are kept');
    }

    public function testSubscriberOnlyActsInReceiverMode(): void
    {
        $store = new InMemoryWebhookInbox();
        $subscriber = new WebhookReceiverSubscriber(new WebhookReceiver($store));
        $kernel = $this->createStub(\Symfony\Component\HttpKernel\HttpKernelInterface::class);

        $event = new \Symfony\Component\HttpKernel\Event\RequestEvent($kernel, $this->post('/webhook/uber', '{}'), \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);
        self::assertNull($event->getResponse(), 'API host keeps the current handlers');

        $_ENV['WEBHOOK_RECEIVER_MODE'] = '1';
        $event = new \Symfony\Component\HttpKernel\Event\RequestEvent($kernel, $this->post('/webhook/uber', '{}'), \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);
        self::assertSame(200, $event->getResponse()?->getStatusCode());
        self::assertCount(1, $store->documents['uber']);
    }

    private function post(string $uri, string $body, array $server = []): Request
    {
        return Request::create($uri, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    private function api(string $method, string $uri, string $token, string $body = ''): Request
    {
        return Request::create($uri, $method, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token], $body);
    }
}
