<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookReceiver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebhookReceiver\Receiver;
use WebhookReceiver\Spool;

require_once __DIR__ . '/../../webhook-receiver/src/Receiver.php';
require_once __DIR__ . '/../../webhook-receiver/src/Spool.php';

/** Minimal receiver of webhook.controleonline.com (api-platform-integration#455). */
final class ReceiverTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $stored = [];

    private function receiver(array $env = [], bool $failStore = false, ?Spool $spool = null): Receiver
    {
        return new Receiver(
            function (string $p, string $id, array $doc) use ($failStore): void {
                if ($failStore) {
                    throw new \RuntimeException('down');
                }
                $this->stored[] = [$p, $id, $doc];
            },
            static fn (string $name): string => $env[$name] ?? '',
            $spool !== null ? $spool->put(...) : null,
        );
    }

    public function testStoresRawEventAndAnswersFast(): void
    {
        [$status, $body] = $this->receiver()->handle('POST', '/webhook/ifood', '', ['x-ifood-signature' => 'abc', 'host' => 'x', 'cf-ray' => '1'], '{"code":"PLC"}', 1_700_000_000);

        self::assertSame(202, $status);
        self::assertTrue($body['accepted']);
        [$provider, $id, $doc] = $this->stored[0];
        self::assertSame('ifood', $provider);
        self::assertSame($body['id'], $id);
        self::assertSame('{"code":"PLC"}', $doc['body']);
        self::assertSame(['x-ifood-signature' => 'abc'], $doc['headers']);
        self::assertSame('unchecked', $doc['signature']);
        self::assertSame('2023-11-14T22:13:20Z', $doc['receivedAt']);
    }

    public function testSameDeliveryIsSameDocumentId(): void
    {
        $r = $this->receiver();
        $r->handle('POST', '/webhook/uber', '', [], '{"a":1}');
        $r->handle('POST', '/webhook/uber', '', [], '{"a":1}');
        $r->handle('POST', '/webhook/uber', '', [], '{"a":2}');

        self::assertSame($this->stored[0][1], $this->stored[1][1]);
        self::assertNotSame($this->stored[0][1], $this->stored[2][1]);
    }

    #[DataProvider('routes')]
    public function testRoutes(string $path, string $provider): void
    {
        self::assertSame($provider, Receiver::provider('POST', $path));
    }

    public static function routes(): array
    {
        return [
            ['/webhook/99food', 'food99'], ['/webhook/whatsapp-cloud', 'whatsapp'], ['/webhook/github', 'github'],
            ['/github/webhook', 'github'], ['/webhook/asaas/return/12', 'asaas'], ['/webhook/clicksign', 'clicksign'],
            ['/oauth/mercadolivre/notifications', 'mercadolivre'], ['/erp.jaguncos.com.br/oauth/mercadolivre/notifications', 'mercadolivre'],
        ];
    }

    public function testUnknownPathAndMethodAreRejectedWithoutStoring(): void
    {
        self::assertSame(404, $this->receiver()->handle('POST', '/qualquer/coisa', '', [], '{}')[0]);
        self::assertSame(404, $this->receiver()->handle('GET', '/webhook/ifood', '', [], '')[0]);
        self::assertSame([], $this->stored);
    }

    public function testSignatureIsCheckedWhenTheSecretIsGlobal(): void
    {
        $body = '{"zen":"x"}';
        $env = ['WEBHOOK_SECRET_GITHUB' => 's3cret'];
        $good = 'sha256=' . hash_hmac('sha256', $body, 's3cret');

        self::assertSame(401, $this->receiver($env)->handle('POST', '/webhook/github', '', ['x-hub-signature-256' => 'sha256=bad'], $body)[0]);
        self::assertSame(401, $this->receiver($env)->handle('POST', '/webhook/github', '', [], $body)[0]);
        self::assertSame([], $this->stored, 'forged events are never stored');
        self::assertSame(200, $this->receiver($env)->handle('POST', '/webhook/github', '', ['x-hub-signature-256' => $good], $body)[0]);
        self::assertSame('ok', $this->stored[0][2]['signature']);

        $ifood = hash_hmac('sha256', $body, 'k');
        self::assertSame(202, $this->receiver(['WEBHOOK_SECRET_IFOOD' => 'k'])->handle('POST', '/webhook/ifood', '', ['x-ifood-signature' => $ifood], $body)[0]);
    }

    public function testFirestoreDownAnswers503SoTheProviderRetries(): void
    {
        [$status, , $headers] = $this->receiver([], true)->handle('POST', '/webhook/ifood', '', [], '{}');

        self::assertSame(503, $status);
        self::assertSame('30', $headers['Retry-After']);
    }

    public function testFirestoreDownSpoolsToDiskAndDrainsLater(): void
    {
        $dir = sys_get_temp_dir() . '/spool-test-' . uniqid();
        $spool = new Spool($dir);
        [$status, $body] = $this->receiver([], true, $spool)->handle('POST', '/webhook/asaas/return/1', '', [], '{"event":"PAYMENT_RECEIVED"}');

        self::assertSame(202, $status);
        self::assertTrue($body['spooled']);
        $drained = [];
        self::assertSame(1, $spool->drain(function (string $p, string $id, array $doc) use (&$drained): void { $drained[] = [$p, $id, $doc['body']]; }));
        self::assertSame([['asaas', $body['id'], '{"event":"PAYMENT_RECEIVED"}']], $drained);
        self::assertSame(0, $spool->drain(static fn () => null), 'drained files are gone');
        @rmdir($dir);
    }

    public function testBinaryBodyIsStoredAsBase64(): void
    {
        $this->receiver()->handle('POST', '/webhook/uber', '', [], "\xff\xfe\x00");
        self::assertSame('base64', $this->stored[0][2]['bodyEncoding']);
        self::assertSame("\xff\xfe\x00", base64_decode($this->stored[0][2]['body']));
    }

    public function testWhatsAppHandshake(): void
    {
        $env = ['WHATSAPP_VERIFY_TOKEN' => 'tok'];
        $ok = $this->receiver($env)->handle('GET', '/webhook/whatsapp-cloud', 'hub_mode=subscribe&hub_verify_token=tok&hub_challenge=123', [], '');
        self::assertSame([200, '123'], [$ok[0], $ok[1]['__raw']]);
        self::assertSame(403, $this->receiver($env)->handle('GET', '/webhook/whatsapp-cloud', 'hub_mode=subscribe&hub_verify_token=x&hub_challenge=1', [], '')[0]);
    }
}
