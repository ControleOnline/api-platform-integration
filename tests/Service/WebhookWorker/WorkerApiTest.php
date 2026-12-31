<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Integration\Tests\WebhookReceiver\FakeCloud;
use ControleOnline\Integration\Tests\WebhookReceiver\ProviderHandlers;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\GuardedDispatcher;
use ControleOnline\Service\WebhookWorker\WorkerAuth;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use WebhookReceiver\Receiver;
use WebhookWorker\Endpoint;

require_once __DIR__ . '/WebhookConsumerTest.php';
require_once __DIR__ . '/../../WebhookReceiver/ProvidersEndToEndTest.php';

/** Worker without database <-> internal batch endpoint of the API (api-platform-integration#455). */
final class WorkerApiTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_WORKER_TOKEN'], $_ENV['WEBHOOK_WORKER_ALLOWED_IPS'], $_ENV['WEBHOOK_WORKER_SERVICE_ACCOUNT'], $_ENV['WEBHOOK_WORKER_AUDIENCE']);
    }

    private function cloud(int $events, ?MemConsolidation $store = null): FakeCloud
    {
        $cloud = new FakeCloud(new ProviderHandlers(200), $store ?? new MemConsolidation());
        for ($i = 0; $i < $events; ++$i) {
            $cloud->write('mercadolivre', "e$i", [
                'method' => 'POST', 'path' => '/oauth/mercadolivre/notifications', 'query' => '', 'headers' => [],
                'body' => '{"resource":"/orders/' . $i . '"}', 'bodyEncoding' => 'raw', 'attempts' => 0, 'receivedAt' => '2026-12-29T10:00:00Z',
            ]);
        }

        return $cloud;
    }

    public function testDrainSendsInBatchesAndEmptiesFirebase(): void
    {
        $cloud = $this->cloud(130);
        $summary = $cloud->worker()->drain();

        self::assertSame(130, $summary['deleted']);
        self::assertSame(7, $cloud->batches, 'pages of 100 in batches of 20');
        self::assertSame([], $cloud->documents);
    }

    public function testApiDownChangesNothingInFirebaseAndAsksForRetry(): void
    {
        $cloud = $this->cloud(2);
        $before = $cloud->documents;
        foreach ([0, 401, 409, 500, 503] as $status) {
            $cloud->apiStatus = $status;
            [$answer] = Endpoint::handle($cloud->worker(), self::env(), 'POST', '/run', str_repeat('t', 32), '{"provider":"mercadolivre","id":"e0"}');
            self::assertSame(503, $answer, "API $status");
            self::assertSame($before, $cloud->documents);
        }
    }

    /** A deploy answers 500 to everything for a minute or two: any number of tries, no attempt counted. */
    public function testDeployOfTheApiKeepsTheEventUntilItComesBack(): void
    {
        $cloud = $this->cloud(1);
        $before = $cloud->documents;
        $run = static fn (): int => Endpoint::handle($cloud->worker(), self::env(), 'POST', '/run', str_repeat('t', 32), '{"provider":"mercadolivre","id":"e0"}')[0];
        $cloud->apiStatus = 500;
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(503, $run());
        }
        self::assertSame($before, $cloud->documents, 'attempts still 0');

        $cloud->apiStatus = 200;
        self::assertSame(200, $run());
        self::assertSame([], $cloud->documents);
    }

    public function testTriggerProcessesOnlyTheAnnouncedEventAndIgnoresAGoneOne(): void
    {
        $cloud = $this->cloud(2);
        $run = static fn (string $body): array => Endpoint::handle($cloud->worker(), self::env(), 'POST', '/run', str_repeat('t', 32), $body);

        self::assertSame(200, $run('{"provider":"mercadolivre","id":"e1"}')[0]);
        self::assertSame(['mercadolivre/e0'], array_keys($cloud->documents));
        self::assertSame(200, $run('{"provider":"mercadolivre","id":"e1"}')[0]);
        self::assertSame(1, $cloud->batches, 'nothing sent for a removed event');
    }

    public function testRefusedEventAnswers409UntilItLeavesFirebase(): void
    {
        $store = new MemConsolidation();
        $cloud = new FakeCloud(new ProviderHandlers(200), $store);
        $cloud->write('github', 'g', ['method' => 'POST', 'path' => '/webhook/github', 'query' => '', 'headers' => [], 'body' => '{}', 'bodyEncoding' => 'raw', 'attempts' => 0, 'receivedAt' => '2026-12-29T10:00:00Z']);
        $run = static fn (): int => Endpoint::handle($cloud->worker(), self::env(), 'POST', '/run', str_repeat('t', 32), '{"provider":"github","id":"g"}')[0];

        self::assertSame(409, $run(), 'bad signature: attempt 1 counted');
        $counted = $cloud->documents;
        self::assertSame(409, $run(), 'inside the back-off');
        self::assertSame($counted, $cloud->documents, 'no attempt counted');

        $cloud->documents['github/g']['attempts'] = ['integerValue' => '9'];
        unset($cloud->documents['github/g']['lastAttemptAt']);
        self::assertSame(200, $run());
        self::assertSame([], $cloud->documents);
        self::assertSame('dead', current($store->rows)['status']);
    }

    public function testEndpointOfTheWorkerRequiresTheTriggerToken(): void
    {
        $cloud = $this->cloud(1);
        foreach (['', 'wrong'] as $token) {
            self::assertSame(401, Endpoint::handle($cloud->worker(), self::env(), 'POST', '/run', $token, '')[0]);
        }
        self::assertSame(401, Endpoint::handle($cloud->worker(), static fn (string $n): string => '', 'POST', '/run', '', '')[0], 'no token configured = closed');
        self::assertCount(1, $cloud->documents);
    }

    public function testAlreadyConsolidatedEventIsOnlyDeleted(): void
    {
        $store = new MemConsolidation();
        $store->record('mercadolivre', 'e0', 'done', 200, 1, new \DateTimeImmutable(), null, null, new \DateTimeImmutable());
        $kernel = new ProviderHandlers(200);
        $cloud = new FakeCloud($kernel, $store);
        $cloud->write('mercadolivre', 'e0', ['method' => 'POST', 'path' => '/oauth/mercadolivre/notifications', 'headers' => [], 'body' => '{}']);

        self::assertSame(1, $cloud->worker()->drain()['deleted']);
        self::assertSame([], $kernel->requests, 'never processed twice');
    }

    public function testBatchNeverReachesARouteOutsideTheProviderTable(): void
    {
        self::assertSame(Receiver::ROUTES, GuardedDispatcher::ROUTES);

        $dispatcher = new FakeDispatcher([200, 200, 200, 200]);
        $event = static fn (string $id, string $provider, string $path, string $method = 'POST'): array => ['provider' => $provider, 'id' => $id, 'method' => $method, 'path' => $path];
        $answer = (new BatchProcessor(new MemConsolidation()))->process([
            $event('a', 'github', '/users/create-account'),
            $event('b', 'ifood', '/webhook/github'),
            $event('c', 'github', '/webhook/github', 'DELETE'),
            $event('d', 'github', '/webhook/internal/v1/batch'),
            'garbage',
            $event('../x', 'github', '/webhook/github'),
        ], $dispatcher, static function (): void {
        });

        self::assertSame(0, $dispatcher->calls);
        self::assertSame(['retry', 'retry', 'retry', 'retry'], array_column($answer['results'], 'action'));
        self::assertSame(422, $answer['results'][0]['status']);
    }

    public function testTimeBudgetLeavesTheRestQueued(): void
    {
        $dispatcher = new class () implements \ControleOnline\Service\WebhookWorker\WebhookDispatcher {
            public function dispatch(string $id, array $event): array
            {
                usleep(1_100_000);

                return [200, ''];
            }
        };
        $event = static fn (string $id): array => ['provider' => 'github', 'id' => $id, 'method' => 'POST', 'path' => '/webhook/github'];
        $answer = (new BatchProcessor(new MemConsolidation()))->process([$event('a'), $event('b')], $dispatcher, static function (): void {
        }, 1);

        self::assertSame(['delete', 'keep'], array_column($answer['results'], 'action'));
    }

    public function testApiAuthenticationNeedsSecretAndSourceIp(): void
    {
        $token = FakeCloud::TOKEN;
        $request = static fn (string $given, string $ip, array $server = []): Request => Request::create('/webhook/internal/v1/batch', 'POST', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_X_WEBHOOK_WORKER_TOKEN' => $given] + $server);

        self::assertSame(404, WorkerAuth::check($request($token, '10.1.2.3')), 'not configured = does not exist');
        $_ENV['WEBHOOK_WORKER_TOKEN'] = $token;
        self::assertSame(404, WorkerAuth::check($request($token, '10.1.2.3')), 'no IP list = closed');
        $_ENV['WEBHOOK_WORKER_ALLOWED_IPS'] = '191.252.92.186, 10.0.0.0/24';

        self::assertSame(200, WorkerAuth::check($request($token, '191.252.92.186')));
        self::assertSame(200, WorkerAuth::check($request($token, '10.0.0.7')));
        self::assertSame(401, WorkerAuth::check($request('wrong', '191.252.92.186')));
        self::assertSame(403, WorkerAuth::check($request($token, '8.8.8.8')));
        self::assertSame(403, WorkerAuth::check($request($token, '8.8.8.8', ['HTTP_X_FORWARDED_FOR' => '191.252.92.186'])), 'forged header');
    }

    public function testGoogleIdentityReplacesTheIpAndNeverTheSecret(): void
    {
        $_ENV['WEBHOOK_WORKER_TOKEN'] = FakeCloud::TOKEN;
        $_ENV['WEBHOOK_WORKER_SERVICE_ACCOUNT'] = 'worker@p.iam.gserviceaccount.com';
        $identity = static fn (string $token, string $audience): ?string => $audience !== 'https://api' ? null
            : ['good' => 'worker@p.iam.gserviceaccount.com', 'other' => 'someone@p.iam.gserviceaccount.com'][$token] ?? null;
        $check = static fn (string $secret, string $token, ?\Closure $verify): int => WorkerAuth::check(Request::create('/webhook/internal/v1/batch', 'POST', [], [], [], [
            'REMOTE_ADDR' => '8.8.8.8', 'HTTP_X_WEBHOOK_WORKER_TOKEN' => $secret, 'HTTP_X_WEBHOOK_WORKER_IDENTITY' => $token,
        ]), $verify);

        self::assertSame(404, $check(FakeCloud::TOKEN, 'good', $identity), 'account without audience = not configured');
        $_ENV['WEBHOOK_WORKER_AUDIENCE'] = 'https://api';
        self::assertSame(200, $check(FakeCloud::TOKEN, 'good', $identity));
        self::assertSame(401, $check('wrong', 'good', $identity));
        self::assertSame(403, $check(FakeCloud::TOKEN, 'other', $identity));
        self::assertSame(403, $check(FakeCloud::TOKEN, '', $identity));
        self::assertSame(403, $check(FakeCloud::TOKEN, 'good', null), 'no verifier = closed');
        $_ENV['WEBHOOK_WORKER_ALLOWED_IPS'] = '10.0.0.1';
        self::assertSame(403, $check(FakeCloud::TOKEN, 'good', $identity), 'both configured = both required');
    }

    public function testWorkerSendsItsIdentityOnlyWhenConfigured(): void
    {
        $sent = [];
        $http = static function (string $method, string $url, string $body, array $headers) use (&$sent): array {
            if (str_contains($url, '/identity?')) {
                self::assertStringEndsWith('audience=https%3A%2F%2Fapi', $url);

                return [200, "id-token\n"];
            }
            if (str_contains($url, 'metadata.google.internal')) {
                return [200, '{"access_token":"t"}'];
            }
            if (str_ends_with($url, '/batch')) {
                $sent[] = $headers;

                return [200, '{"results":[]}'];
            }

            return [200, '{"name":"projects/p/databases/d/documents/webhooks/github/events/e","fields":{}}'];
        };
        foreach (['', 'https://api'] as $audience) {
            $env = static fn (string $name): string => ['WEBHOOK_API_URL' => 'https://api', 'WEBHOOK_WORKER_TOKEN' => 'x', 'FIRESTORE_PROJECT' => 'p', 'WEBHOOK_API_AUDIENCE' => $audience][$name] ?? '';
            \WebhookWorker\build($env, $http)->one('github', 'e');
        }

        self::assertNotContains('X-Webhook-Worker-Identity: id-token', $sent[0]);
        self::assertContains('X-Webhook-Worker-Identity: id-token', $sent[1]);
    }

    private static function env(): \Closure
    {
        return static fn (string $name): string => $name === 'WEBHOOK_TRIGGER_TOKEN' ? str_repeat('t', 32) : '';
    }
}
