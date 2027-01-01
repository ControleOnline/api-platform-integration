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

    /** Exact table of the console switch (CON-1757 / #455): same path, only the host changes. */
    #[DataProvider('routes')]
    public function testRoutesOfTheConsoleSwitch(string $path, string $provider, int $status): void
    {
        self::assertSame($provider, Receiver::provider('POST', $path));
        // GitHub and Clicksign are only accepted signed with their global secret (#492, #494).
        [$env, $headers] = match ($provider) {
            'github' => [['WEBHOOK_SECRET_GITHUB' => 'gh'], ['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', '{}', 'gh')]],
            'clicksign' => [['WEBHOOK_SECRET_CLICKSIGN' => 'cs'], ['content-hmac' => 'sha256=' . hash_hmac('sha256', '{}', 'cs')]],
            default => [[], []],
        };
        self::assertSame($status, $this->receiver($env)->handle('POST', $path, '', $headers, '{}')[0]);
        self::assertSame($provider, $this->stored[0][0]);
    }

    public static function routes(): array
    {
        return [
            'iFood' => ['/webhook/ifood', 'ifood', 202],
            '99Food' => ['/webhook/99food', 'food99', 200],
            'Mercado Livre' => ['/oauth/mercadolivre/notifications', 'mercadolivre', 200],
            'Mercado Livre /{appDomain}/' => ['/erp.jaguncos.com.br/oauth/mercadolivre/notifications', 'mercadolivre', 200],
            'Uber' => ['/webhook/uber', 'uber', 200],
            'WhatsApp' => ['/webhook/whatsapp', 'whatsapp', 200],
            'WhatsApp Cloud' => ['/webhook/whatsapp-cloud', 'whatsapp_cloud', 200],
            'GitHub' => ['/webhook/github', 'github', 200],
            'GitHub legacy' => ['/github/webhook', 'github', 200],
            'GitHub OAuth app' => ['/oauth/github/notifications', 'github', 200],
            'Asaas' => ['/webhook/asaas/return/12', 'asaas', 202],
            'Clicksign' => ['/webhook/clicksign', 'clicksign', 200],
            'api-whisper' => ['/webhook/transcription', 'transcription', 200],
        ];
    }

    #[DataProvider('notRoutes')]
    public function testNearMissesAreNotWebhooks(string $path): void
    {
        self::assertNull(Receiver::provider('POST', $path));
    }

    public static function notRoutes(): array
    {
        return [['/webhook/asaas/return/'], ['/webhook/asaas/return/1/x'], ['/a/b/oauth/mercadolivre/notifications'], ['/webhook/N8N'],
            ['/webhook/transcription/x'], ['/webhook/ifood/x'], ['/webhook/whatsapp-cloudx']];
    }

    public function testUnknownPathAndMethodAreRejectedWithoutStoring(): void
    {
        self::assertSame(404, $this->receiver()->handle('POST', '/qualquer/coisa', '', [], '{}')[0]);
        self::assertSame(404, $this->receiver()->handle('GET', '/webhook/ifood', '', [], '')[0]);
        self::assertSame([], $this->stored);
    }

    public function testTranscriptionCallbackChecksTheSharedToken(): void
    {
        $r = $this->receiver(['WHISPER_CALLBACK_TOKEN' => 's3cret']);

        self::assertSame(401, $r->handle('POST', '/webhook/transcription', '', [], '{}')[0]);
        self::assertSame(401, $r->handle('POST', '/webhook/transcription', '', ['x-whisper-token' => 'bad'], '{}')[0]);
        self::assertSame([], $this->stored);
        self::assertSame(200, $r->handle('POST', '/webhook/transcription', '', ['x-whisper-token' => 's3cret'], '{}')[0]);
    }

    /** HMAC-SHA256 of the raw body, per provider whose secret is global. */
    #[DataProvider('signedProviders')]
    public function testHmacPerProvider(string $path, string $provider, string $header, string $scheme, string $env, int $ok): void
    {
        $body = '{"event":"x","n":1}';
        $secrets = [$env => 's3cret'];
        $hex = hash_hmac('sha256', $body, 's3cret');
        $good = $scheme === 'hex' ? $hex : 'sha256=' . $hex;

        if ($provider === 'ifood') {
            // An order signed with a secret this host does not know is kept for the API to decide.
            self::assertSame(202, $this->receiver($secrets)->handle('POST', $path, '', [$header => 'bad'], $body)[0]);
            self::assertSame('invalid', $this->stored[0][2]['signature']);
            $this->stored = [];
        } else {
            self::assertSame(401, $this->receiver($secrets)->handle('POST', $path, '', [$header => $scheme === 'hex' ? str_repeat('0', 64) : 'sha256=bad'], $body)[0]);
            self::assertSame(401, $this->receiver($secrets)->handle('POST', $path, '', [], $body)[0], 'missing signature');
            self::assertSame(401, $this->receiver($secrets)->handle('POST', $path, '', [$header => $good], $body . ' ')[0], 'body changed by one byte');
            self::assertSame([], $this->stored, 'forged events are never stored');
        }

        self::assertSame($ok, $this->receiver($secrets)->handle('POST', $path, '', [$header => $good], $body)[0]);
        self::assertSame([$provider, 'ok'], [$this->stored[0][0], $this->stored[0][2]['signature']]);
        self::assertSame($good, $this->stored[0][2]['headers'][$header], 'signature header kept for the handler');

        if ($provider === 'github' || $provider === 'clicksign') {
            self::assertSame(503, $this->receiver()->handle('POST', $path, '', [$header => $good], $body)[0], 'no global secret: refused');
            self::assertCount(1, $this->stored, 'nothing stored without proof of origin');

            return;
        }
        self::assertSame($ok, $this->receiver()->handle('POST', $path, '', [], $body)[0], 'no global secret: stored unchecked, the handler validates');
        self::assertSame('unchecked', $this->stored[1][2]['signature']);
    }

    /** GitHub has no per-tenant secret: without WEBHOOK_SECRET_GITHUB nothing reaches Firestore (#492). */
    #[DataProvider('githubPaths')]
    public function testGithubWithoutSecretIsRefusedAndNeverStored(string $path): void
    {
        $body = '{"zen":"teste"}';
        $signed = ['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', $body, '')];

        foreach ([[], $signed] as $headers) {
            [$status, $answer, $extra] = $this->receiver()->handle('POST', $path, '', $headers, $body);
            self::assertSame(503, $status);
            self::assertFalse($answer['accepted']);
            self::assertArrayHasKey('Retry-After', $extra);
        }
        self::assertSame([], $this->stored);
    }

    public static function githubPaths(): array
    {
        return [['/webhook/github'], ['/github/webhook'], ['/oauth/github/notifications']];
    }

    /** Clicksign has no per-tenant secret either: without WEBHOOK_SECRET_CLICKSIGN nothing reaches Firestore (#494). */
    public function testClicksignWithoutSecretIsRefusedAndNeverStored(): void
    {
        $body = '{"event":{"name":"sign"}}';
        $signed = ['content-hmac' => 'sha256=' . hash_hmac('sha256', $body, '')];

        foreach ([[], $signed] as $headers) {
            [$status, $answer, $extra] = $this->receiver()->handle('POST', '/webhook/clicksign', 'company=7', $headers, $body);
            self::assertSame(503, $status);
            self::assertFalse($answer['accepted']);
            self::assertArrayHasKey('Retry-After', $extra);
        }
        self::assertSame([], $this->stored);
    }

    /** The API answers a KEEPALIVE with the stores that stay online (iFoodController): same answer here. */
    public function testIfoodKeepaliveIsAnsweredLikeTheApi(): void
    {
        $env = ['WEBHOOK_SECRET_IFOOD' => 'app-one, app-two'];
        $sign = static fn (string $body, string $secret = 'app-two'): array => ['x-ifood-signature' => hash_hmac('sha256', $body, $secret)];
        $post = fn (string $body, array $headers): array => $this->receiver($env)->handle('POST', '/webhook/ifood', '', $headers, $body, 1_700_000_100);

        $one = '{"code":"KEEPALIVE","fullCode":"KEEPALIVE","id":"k1","merchantIds":["m-1","m-2","m-1",""]}';
        self::assertSame([202, ['merchantIds' => ['m-1', 'm-2']], []], $post($one, $sign($one)));
        self::assertSame([202, ['merchantIds' => ['m-1', 'm-2']], []], $post($one, $sign($one, 'app-one')));

        $app = '{"code":"KEEPALIVE","id":"k2"}';
        self::assertSame([202, ['accepted' => true, 'queued' => 0], []], $post($app, $sign($app)));

        self::assertSame(401, $post($one, ['x-ifood-signature' => 'bad'])[0]);
        self::assertSame(401, $post($one, [])[0]);
        self::assertSame(503, $this->receiver()->handle('POST', '/webhook/ifood', '', $sign($one), $one)[0], 'no secret: never a wrong 2xx');
    }

    public function testKeepaliveGoesToFirebaseOncePerIntervalAndNeverDependsOnIt(): void
    {
        $body = '{"code":"KEEPALIVE","merchantIds":["m-1"]}';
        $env = ['WEBHOOK_SECRET_IFOOD' => 's'];
        $headers = ['x-ifood-signature' => hash_hmac('sha256', $body, 's')];
        $seen = [];
        $receiver = new Receiver(
            function (string $p, string $id, array $doc): void {
                $this->stored[] = [$p, $id, $doc];
            },
            static fn (string $name): string => $env[$name] ?? '',
            null,
            static function (string $key) use (&$seen): bool {
                $new = !isset($seen[$key]);
                $seen[$key] = true;

                return $new;
            },
        );
        foreach ([0, 30, 60, 290, 300] as $second) {
            self::assertSame(['merchantIds' => ['m-1']], $receiver->handle('POST', '/webhook/ifood', '', $headers, $body, 1_700_000_100 + $second)[1]);
        }
        self::assertCount(2, $this->stored);
        self::assertSame($body, $this->stored[0][2]['body']);

        self::assertSame([202, ['merchantIds' => ['m-1']], []], $this->receiver($env, true)->handle('POST', '/webhook/ifood', '', $headers, $body), 'Firestore down');
    }

    public function testOrderDeliveredTogetherWithAKeepaliveIsStored(): void
    {
        $body = '[{"code":"KEEPALIVE","merchantIds":["m-1"]},{"code":"PLC","fullCode":"PLACED","orderId":"o-1"}]';
        $r = $this->receiver(['WEBHOOK_SECRET_IFOOD' => 's']);
        $headers = ['x-ifood-signature' => hash_hmac('sha256', $body, 's')];

        self::assertSame([202, ['merchantIds' => ['m-1']], []], $r->handle('POST', '/webhook/ifood', '', $headers, $body));
        self::assertSame($body, $this->stored[0][2]['body']);
        self::assertSame(401, $r->handle('POST', '/webhook/ifood', '', ['x-ifood-signature' => 'bad'], $body)[0]);
        self::assertCount(1, $this->stored);
    }

    public function test99FoodReadsErrno(): void
    {
        $answer = $this->receiver()->handle('POST', '/webhook/99food', '', [], '{"type":"orderNew"}')[1];
        self::assertSame([0, 'ok'], [$answer['errno'], $answer['errmsg']]);
    }

    public static function signedProviders(): array
    {
        return [
            'GitHub' => ['/webhook/github', 'github', 'x-hub-signature-256', 'sha256=', 'WEBHOOK_SECRET_GITHUB', 200],
            'WhatsApp Cloud (Meta)' => ['/webhook/whatsapp-cloud', 'whatsapp_cloud', 'x-hub-signature-256', 'sha256=', 'WEBHOOK_SECRET_WHATSAPP', 200],
            'iFood' => ['/webhook/ifood', 'ifood', 'x-ifood-signature', 'hex', 'WEBHOOK_SECRET_IFOOD', 202],
            'Uber' => ['/webhook/uber', 'uber', 'x-uber-signature', 'hex', 'WEBHOOK_SECRET_UBER', 200],
            'Clicksign' => ['/webhook/clicksign', 'clicksign', 'content-hmac', 'sha256=', 'WEBHOOK_SECRET_CLICKSIGN', 200],
        ];
    }

    public function testUppercaseHexSignatureIsAccepted(): void
    {
        $body = '{"a":1}';
        $sig = strtoupper(hash_hmac('sha256', $body, 'k'));
        self::assertSame(200, $this->receiver(['WEBHOOK_SECRET_UBER' => 'k'])->handle('POST', '/webhook/uber', '', ['x-uber-signature' => $sig], $body)[0]);
    }

    public function testMetaSecretDoesNotBlockTheAuthenticatedWhatsAppGateway(): void
    {
        // /webhook/whatsapp has no Meta signature: the Meta app secret must not refuse it.
        $env = ['WEBHOOK_SECRET_WHATSAPP' => 'meta-app-secret'];
        self::assertSame(200, $this->receiver($env)->handle('POST', '/webhook/whatsapp', '', ['authorization' => 'Bearer x'], '{"m":1}')[0]);
        self::assertSame(['whatsapp', 'unchecked'], [$this->stored[0][0], $this->stored[0][2]['signature']]);
        self::assertSame('Bearer x', $this->stored[0][2]['headers']['authorization']);
    }

    public function testProviderSecretsAreIndependent(): void
    {
        $body = '{}';
        $github = 'sha256=' . hash_hmac('sha256', $body, 'gh');
        // A GitHub-signed body does not pass as WhatsApp Cloud (different secret).
        self::assertSame(401, $this->receiver(['WEBHOOK_SECRET_GITHUB' => 'gh', 'WEBHOOK_SECRET_WHATSAPP' => 'meta'])->handle('POST', '/webhook/whatsapp-cloud', '', ['x-hub-signature-256' => $github], $body)[0]);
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

    /** Meta sends hub.mode / hub.verify_token / hub.challenge with dots (PHP reads them as hub_*). */
    #[DataProvider('metaPaths')]
    public function testMetaHandshakeVerifyToken(string $path): void
    {
        $env = ['WHATSAPP_CLOUD_VERIFY_TOKEN' => 'tok'];
        $ok = $this->receiver($env)->handle('GET', $path, 'hub.mode=subscribe&hub.verify_token=tok&hub.challenge=1158201444', [], '');
        self::assertSame([200, '1158201444'], [$ok[0], $ok[1]['__raw']]);

        self::assertSame(403, $this->receiver($env)->handle('GET', $path, 'hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1', [], '')[0]);
        self::assertSame(403, $this->receiver($env)->handle('GET', $path, 'hub.mode=unsubscribe&hub.verify_token=tok&hub.challenge=1', [], '')[0]);
        self::assertSame(403, $this->receiver($env)->handle('GET', $path, 'hub.challenge=1', [], '')[0]);
        self::assertSame(404, $this->receiver()->handle('GET', $path, 'hub.mode=subscribe&hub.verify_token=&hub.challenge=1', [], '')[0], 'no token configured: never echoes');
        self::assertSame([], $this->stored, 'the handshake stores nothing');

        $legacy = $this->receiver(['WHATSAPP_VERIFY_TOKEN' => 'old'])->handle('GET', $path, 'hub.mode=subscribe&hub.verify_token=old&hub.challenge=7', [], '');
        self::assertSame([200, '7'], [$legacy[0], $legacy[1]['__raw']]);
    }

    public static function metaPaths(): array
    {
        return [['/webhook/whatsapp'], ['/webhook/whatsapp-cloud']];
    }
}
