<?php

namespace ControleOnline\Integration\Tests\Service\RealtimeFirebase;

use ControleOnline\Command\RealtimeFirebaseCleanupCommand;
use ControleOnline\Service\RealtimeFirebase\FirebaseMessagingAccount;
use ControleOnline\Service\RealtimeFirebase\RealtimeChannel;
use ControleOnline\Service\RealtimeFirebase\RealtimeDatabaseClient;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebaseKeys;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebasePublisher;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class RealtimeFirebaseTest extends TestCase
{
    private array $history = [];

    protected function setUp(): void
    {
        RealtimeChannel::override(true);
    }

    protected function tearDown(): void
    {
        RealtimeChannel::override(null);
    }

    public function testFirebaseOnlyIgnoresTheCompanyOptOut(): void
    {
        RealtimeChannel::override(false);
        $publisher = $this->publisher(['1'], false, [new Response(204)]);
        $publisher->publish('{}', 'Websocket', [$this->device(1, 'a')]);

        self::assertCount(1, $this->history, 'Firebase is the only channel: the opt-out would silence the device');
    }

    public function testChannelFollowsTheEnvSwitch(): void
    {
        RealtimeChannel::override(null);
        $previous = $_SERVER[RealtimeChannel::ENV] ?? null;
        try {
            $_SERVER[RealtimeChannel::ENV] = '0';
            self::assertFalse(RealtimeChannel::websocketQueueEnabled());
            self::assertTrue(RealtimeChannel::firebaseOnly('websocket'));
            self::assertFalse(RealtimeChannel::firebaseOnly('PushNotification'));

            $_SERVER[RealtimeChannel::ENV] = '1';
            self::assertSame(class_exists(RealtimeChannel::WEBSOCKET_SERVER_CLASS), RealtimeChannel::websocketQueueEnabled());
        } finally {
            if ($previous === null) {
                unset($_SERVER[RealtimeChannel::ENV]);
            } else {
                $_SERVER[RealtimeChannel::ENV] = $previous;
            }
        }
    }

    public function testKeysAreSafeAndPushIdsSortByTime(): void
    {
        self::assertSame('a~2Eb~23c~24d~5Be~5Df~2Fg~7E', RealtimeFirebaseKeys::encode('a.b#c$d[e]f/g~'));
        self::assertSame(20, strlen(RealtimeFirebaseKeys::pushId()));
        self::assertLessThan(0, strcmp(RealtimeFirebaseKeys::pushId(1000), RealtimeFirebaseKeys::pushId(2000)));
        self::assertLessThanOrEqual(768, strlen(RealtimeFirebaseKeys::encode(str_repeat('.', 600))));
    }

    public function testNotConfiguredSkipsWithoutQueriesAndWarnsOnce(): void
    {
        (new \ReflectionProperty(RealtimeFirebasePublisher::class, 'warnedNotConfigured'))->setValue(null, false);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('getConnection');
        $logger = new class extends AbstractLogger {
            public int $count = 0;
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->count++;
            }
        };
        $account = new FirebaseMessagingAccount([]);
        $publisher = new RealtimeFirebasePublisher($manager, $account, new RealtimeDatabaseClient($account), $logger, false);

        $publisher->publish('{}', 'Websocket', [$this->device(1, 'a')]);
        $publisher->publish('{}', 'Websocket', [$this->device(1, 'a')]);

        self::assertSame(1, $logger->count);
    }

    public function testCompanyTurnedOffAndOtherQueuesSendNothing(): void
    {
        $publisher = $this->publisher(['1'], false);
        $publisher->publish('{}', 'Websocket', [$this->device(1, 'a')]);
        $publisher->publish('{}', 'PushNotification', [$this->device(1, 'a')]);

        self::assertCount(0, $this->history);
    }

    public function testDevicesOnByDefaultGetOneDeferredMultiPathWriteWithTheExactPayload(): void
    {
        $publisher = $this->publisher(['3'], true, [new Response(204)]);
        $message = '[{"store":"websocket","a.b":null}]';
        $publisher->publish($message, 'Websocket', [$this->device(1, 'dev.1'), $this->device(2, 'dev2'), $this->device(3, 'off')]);
        self::assertCount(0, $this->history, 'nothing before kernel.terminate');

        $publisher->flush();

        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('https://db.example/.json', (string) $request->getUri()->withQuery(''));
        $body = json_decode((string) $request->getBody(), true);
        self::assertCount(2, $body);
        $first = array_key_first($body);
        self::assertStringStartsWith('tenants/tenant~2Edb/devices/dev~2E1/inbox/', $first);
        self::assertSame(['payload' => $message, 'createdAt' => ['.sv' => 'timestamp']], $body[$first]);
    }

    public function testFailureNeverThrowsAndPausesTheNextWrites(): void
    {
        $publisher = $this->publisher([], false, [new Response(500)]);
        $publisher->publish('{}', 'websocket', [$this->device(1, 'a')]);
        $publisher->publish('{}', 'websocket', [$this->device(1, 'a')]);

        self::assertCount(1, $this->history);
    }

    public function testCustomTokenIsSignedWithTheServiceAccount(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $account = new FirebaseMessagingAccount([
            'FIREBASE_MESSAGING_SERVICE_ACCOUNT' => base64_encode(json_encode(['client_email' => 'sa@example', 'private_key' => $private])),
            'FIREBASE_MESSAGING_DATABASE_URL' => 'https://db.example/',
        ]);

        [$header, $payload, $signature] = explode('.', $account->customToken('device:t:d', ['tenant' => 't', 'device' => 'd']));
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        self::assertTrue($account->isConfigured());
        self::assertSame('https://db.example', $account->databaseUrl());
        self::assertSame('device:t:d', $claims['uid']);
        self::assertSame(['tenant' => 't', 'device' => 'd'], $claims['claims']);
        self::assertSame(3600, $claims['exp'] - $claims['iat']);
        self::assertSame(1, openssl_verify(
            $header . '.' . $payload,
            base64_decode(strtr($signature, '-_', '+/')),
            openssl_pkey_get_details($key)['key'],
            OPENSSL_ALGO_SHA256,
        ));
    }

    public function testCleanupRemovesOldItemsOfEveryTenant(): void
    {
        $account = $this->account();
        $command = new RealtimeFirebaseCleanupCommand($account, new RealtimeDatabaseClient($account, $this->http([
            new Response(200, [], '{"t1":true}'),
            new Response(200, [], '{"d1":true}'),
            new Response(200, [], '{"-old":{"createdAt":1}}'),
            new Response(204),
        ])));

        (new CommandTester($command))->execute([]);

        self::assertCount(4, $this->history);
        self::assertStringContainsString('orderBy=%22%24key%22&endAt=', $this->history[2]['request']->getUri()->getQuery());
        self::assertSame('{"-old":null}', (string) $this->history[3]['request']->getBody());
        self::assertSame('/tenants/t1/devices/d1/inbox.json', $this->history[3]['request']->getUri()->getPath());
    }

    private function publisher(array $disabledIds, bool $deferred, array $responses = []): RealtimeFirebasePublisher
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($disabledIds);
        $connection->method('getDatabase')->willReturn('tenant.db');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $account = $this->account();

        return new RealtimeFirebasePublisher($manager, $account, new RealtimeDatabaseClient($account, $this->http($responses)), null, $deferred);
    }

    private function account(): FirebaseMessagingAccount
    {
        return new class extends FirebaseMessagingAccount {
            public function isConfigured(): bool { return true; }
            public function databaseUrl(): string { return 'https://db.example'; }
            public function accessToken(): string { return 'test-token'; }
        };
    }

    private function http(array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    private function device(int $id, string $identifier): object
    {
        return new class($id, $identifier) {
            public function __construct(private int $id, private string $identifier) {}
            public function getId(): int { return $this->id; }
            public function getDevice(): string { return $this->identifier; }
        };
    }
}
