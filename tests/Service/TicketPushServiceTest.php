<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\DevicePushTokenService;
use ControleOnline\Service\FirebaseCloudMessagingService;
use ControleOnline\Service\NotificationRecipientPreferencesService;
use ControleOnline\Service\TicketPushService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/** Request pushes reach the phone (android) and the browser (web) of the person (app-community#1766). */
final class TicketPushServiceTest extends TestCase
{
    public function testSendsToAndroidAndWebTokensWithTheLinkOnlyOnWeb(): void
    {
        $_SERVER['TICKET_URL'] = 'https://manager.example.test/ticket/{id}';
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'device' => 'a', 'metadata' => json_encode(['pushTokens' => ['manager' => ['android' => ['deviceToken' => 'phone-1', 'peopleId' => '7']]]])],
            ['id' => 2, 'device' => 'b', 'metadata' => json_encode(['pushTokens' => ['crm' => ['web' => ['deviceToken' => 'browser-1', 'peopleId' => '7']]]])],
            ['id' => 3, 'device' => 'c', 'metadata' => json_encode(['pushTokens' => ['crm' => ['web' => ['deviceToken' => 'other', 'peopleId' => '8']]]])],
        ]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $calls = [];
        $fcm = $this->createMock(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(function (...$args) use (&$calls) {
            $calls[$args[0]] = $args[5] ?? null;

            return [];
        });

        try {
            $sent = (new TicketPushService($em, $fcm))->send([7], 'Nova mensagem', 'Oi', 64);
        } finally {
            unset($_SERVER['TICKET_URL']);
        }

        self::assertSame(2, $sent);
        self::assertSame(['phone-1' => [], 'browser-1' => ['link' => 'https://manager.example.test/ticket/64', 'tag' => 'conversation-64']], $calls);
    }

    public function testDeliverReportsTheFcmAnswerPerTokenWithoutThrowing(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $fcm = $this->createStub(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(static function (string $token) {
            if ($token === 'dead') {
                throw new \RuntimeException('Requested entity was not found.');
            }

            return ['name' => 'projects/p/messages/1'];
        });

        $results = (new TicketPushService($em, $fcm))->deliver(['ok-token' => 'android', 'dead' => 'web'], 'T', 'B', ['event' => 'push.test']);

        self::assertSame([true, false], array_column($results, 'ok'));
        self::assertSame('projects/p/messages/1', $results[0]['response']);
        self::assertStringContainsString('not found', $results[1]['error']);
        self::assertSame(TicketPushService::tokenHash('dead'), $results[1]['tokenHash']);
    }

    /** api-platform-integration#375: the saved preference of each recipient decides, per type. */
    public function testSendSkipsRecipientsThatTurnedThisTypeOff(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'device' => 'a', 'metadata' => json_encode(['pushTokens' => ['manager' => ['android' => ['deviceToken' => 'phone-7', 'peopleId' => '7']]]])],
            ['id' => 2, 'device' => 'b', 'metadata' => json_encode(['pushTokens' => ['manager' => ['android' => ['deviceToken' => 'phone-8', 'peopleId' => '8']]]])],
        ]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $preferences = $this->createStub(NotificationRecipientPreferencesService::class);
        $preferences->method('filterPeople')->willReturnCallback(
            static fn (array $ids, string $type, string $channel): array => $channel === 'push'
                ? array_values(array_diff($ids, $type === 'ticket' ? [7] : [8]))
                : $ids
        );
        $sent = [];
        $fcm = $this->createStub(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(function (string $token) use (&$sent) {
            $sent[] = $token;

            return [];
        });
        $service = new TicketPushService($em, $fcm, null, $preferences);

        self::assertSame(1, $service->send([7, 8], 'Nova mensagem', 'Oi', 64));
        self::assertSame(['phone-8'], $sent);

        $sent = [];
        self::assertSame(1, $service->send([7, 8], 'Chamado sem resposta', 'Oi', 64, 'ticketEscalation'));
        self::assertSame(['phone-7'], $sent);

        $sent = [];
        self::assertSame(0, $service->send([7], 'Nova mensagem', 'Oi', 64));
        self::assertSame([], $sent);
    }

    private const PHONE = '6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b';

    /**
     * api-platform-integration#420: one phone with Gestor and CRM (same phoneId) gets a request
     * push in one app only, chosen by the task type; the other person on the phone still gets hers.
     */
    public function testOneAppPerPhoneChosenByTaskType(): void
    {
        $rows = [
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7, self::PHONE)]]),
            $this->row(2, ['crm' => ['android' => $this->entry('crm-7', 7, self::PHONE)]]),
            $this->row(3, ['crm' => ['web' => $this->entry('browser-7', 7)]]),
            // Someone else signed in on the same phone (CRM): a recipient of her own.
            $this->row(4, ['crm' => ['android' => $this->entry('crm-8', 8, self::PHONE)]]),
        ];

        [$service, $sent] = $this->service($rows);
        self::assertSame(3, $service->send([7, 8], 'Novo chamado', '#1', 1, 'ticket', 'relationship'));
        self::assertSame(['crm-7', 'browser-7', 'crm-8'], $sent->tokens);

        [$service, $sent] = $this->service($rows);
        self::assertSame(3, $service->send([7, 8], 'Novo chamado', '#1', 1, 'ticket', 'support'));
        self::assertSame(['gestor-7', 'browser-7', 'crm-8'], $sent->tokens);

        // Messages queued before taskType existed, ia/triage contacts: Gestor first.
        foreach (['', 'ia', 'triage', 'unknown'] as $taskType) {
            [$service, $sent] = $this->service($rows);
            $service->send([7], 'Novo chamado', '#1', 1, 'ticket', $taskType);
            self::assertSame(['gestor-7', 'browser-7'], $sent->tokens, $taskType);
        }
    }

    public function testCommercialRequestGoesToTheGestorWhenTheCrmIsNotOnThePhone(): void
    {
        [$service, $sent] = $this->service([
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7, self::PHONE)]]),
            $this->row(2, ['delivery' => ['android' => $this->entry('delivery-7', 7, self::PHONE)]]),
        ]);

        self::assertSame(1, $service->send([7], 'Novo chamado', '#1', 1, 'ticket', 'relationship'));
        self::assertSame(['gestor-7'], $sent->tokens);
    }

    public function testADeadTokenIsDroppedAndTheNextAppOfThePhoneGetsThePushRightAway(): void
    {
        $pushTokens = $this->createMock(DevicePushTokenService::class);
        $pushTokens->expects(self::once())->method('forgetToken')->with(2, 'crm-7')->willReturn(1);

        [$service, $sent] = $this->service([
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7, self::PHONE)]]),
            $this->row(2, ['crm' => ['android' => $this->entry('crm-7', 7, self::PHONE)]]),
        ], ['crm-7' => 'HTTP 404 UNREGISTERED Requested entity was not found.'], $pushTokens);

        self::assertSame(1, $service->send([7], 'Novo chamado', '#1', 1, 'ticket', 'relationship'));
        self::assertSame(['crm-7', 'gestor-7'], $sent->tokens);
    }

    public function testEntriesWithoutPhoneIdAreSentAsBefore(): void
    {
        $pushTokens = $this->createMock(DevicePushTokenService::class);
        $pushTokens->expects(self::never())->method('forgetToken');

        // Older apps: both register under "manager" on their own device row, without phoneId.
        [$service, $sent] = $this->service([
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7)]]),
            $this->row(2, ['manager' => ['android' => $this->entry('crm-7', 7)]]),
            // One updated app on the phone does not swallow the push of the old one.
            $this->row(3, ['crm' => ['android' => $this->entry('crm-new-7', 7, self::PHONE)]]),
        ], ['gestor-7' => 'HTTP 404 UNREGISTERED gone'], $pushTokens);

        self::assertSame(2, $service->send([7], 'Novo chamado', '#1', 1, 'ticket', 'support'));
        self::assertSame(['gestor-7', 'crm-7', 'crm-new-7'], $sent->tokens);
    }

    public function testDeliveryGroupsOrderUnlistedAppsLastAndSendATokenOnce(): void
    {
        $entry = static fn (string $app, string $token, string $updatedAt = '') => [
            'deviceId' => 1, 'device' => 'd', 'app' => $app, 'platform' => 'android', 'token' => $token,
            'peopleId' => 7, 'updatedAt' => $updatedAt, 'phoneId' => self::PHONE,
        ];
        $groups = TicketPushService::deliveryGroups([
            $entry('ppc', 'ppc-old', '2026-12-01'),
            $entry('ppc', 'ppc-new', '2026-12-20'),
            $entry('crm', 'crm'),
            $entry('manager', 'gestor'),
            $entry('manager', 'gestor'),
        ], 'support');

        self::assertCount(1, $groups);
        self::assertSame(['gestor', 'crm', 'ppc-new', 'ppc-old'], array_column($groups[0], 'token'));
        self::assertSame(['crm', 'manager'], TicketPushService::appOrder(' Relationship '));
        self::assertTrue(TicketPushService::isGoneToken('HTTP 404 NOT_FOUND Requested entity was not found.'));
        self::assertTrue(TicketPushService::isGoneToken('HTTP 404  '));
        self::assertFalse(TicketPushService::isGoneToken('HTTP 429 QUOTA_EXCEEDED'));
        self::assertFalse(TicketPushService::isGoneToken('HTTP 400 INVALID_ARGUMENT'));
    }

    /**
     * app-community#2182: on one device row the CRM already has a phoneId and the Gestor not yet
     * (seen in prod); it is still one phone, so the request reaches only one app.
     */
    public function testEntriesOfTheSameDeviceRowAreOnePhoneEvenWithoutPhoneId(): void
    {
        $rows = [
            $this->row(1, [
                'crm' => ['android' => $this->entry('crm-7', 7, self::PHONE)],
                'manager' => ['android' => $this->entry('gestor-7', 7)],
            ]),
            // Another phone row that shares the phoneId joins the same phone.
            $this->row(2, ['ppc' => ['android' => $this->entry('ppc-7', 7, self::PHONE)]]),
            // Another person on the same row is a recipient of her own.
            $this->row(1, ['crm' => ['android' => $this->entry('crm-8', 8)]]),
        ];

        [$service, $sent] = $this->service($rows);
        self::assertSame(2, $service->send([7, 8], 'Novo chamado', '#134', 134, 'ticket', 'support'));
        self::assertSame(['gestor-7', 'crm-8'], $sent->tokens);

        [$service, $sent] = $this->service($rows);
        self::assertSame(1, $service->send([7], 'Novo chamado', '#135', 135, 'ticket', 'relationship'));
        self::assertSame(['crm-7'], $sent->tokens);
    }

    /** app-community#2182: a retry/redelivery of the same queued warning is not shown again. */
    public function testTheSameDeliveryKeyIsShownOncePerPhone(): void
    {
        $rows = [
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7, self::PHONE)]]),
            $this->row(2, ['crm' => ['android' => $this->entry('crm-7', 7, self::PHONE)]]),
            $this->row(3, ['crm' => ['web' => $this->entry('browser-7', 7)]]),
        ];
        $cache = new InMemoryCachePool();

        [$service, $sent] = $this->service($rows, [], null, $cache);
        self::assertSame(2, $service->send([7], 'Novo chamado', '#134', 134, 'ticket', 'support', 'push-1'));
        self::assertSame(['gestor-7', 'browser-7'], $sent->tokens);

        // Messenger redelivers the same message an hour later: nothing is shown again.
        [$service, $sent] = $this->service($rows, [], null, $cache);
        self::assertSame(0, $service->send([7], 'Novo chamado', '#134', 134, 'ticket', 'support', 'push-1'));
        self::assertSame([], $sent->tokens);

        // A new warning (new key) is delivered; no key keeps the old behaviour.
        [$service, $sent] = $this->service($rows, [], null, $cache);
        self::assertSame(2, $service->send([7], 'Maria · #134', 'Oi', 134, 'ticket', 'support', 'push-2'));
        self::assertSame(2, $service->send([7], 'Chamado sem resposta', 'Oi', 134, 'ticketEscalation', 'support'));
        self::assertSame(2, $service->send([7], 'Chamado sem resposta', 'Oi', 134, 'ticketEscalation', 'support'));
    }

    public function testAFailedPhoneIsTriedAgainOnRetryWhileTheDeliveredOneIsSkipped(): void
    {
        $rows = [
            $this->row(1, ['manager' => ['android' => $this->entry('gestor-7', 7)]]),
            $this->row(2, ['manager' => ['android' => $this->entry('gestor-9', 9)]]),
        ];
        $cache = new InMemoryCachePool();

        [$service, $sent] = $this->service($rows, ['gestor-9' => 'HTTP 503 UNAVAILABLE'], null, $cache);
        self::assertSame(1, $service->send([7, 9], 'Novo chamado', '#1', 1, 'ticket', 'support', 'push-1'));

        [$service, $sent] = $this->service($rows, [], null, $cache);
        self::assertSame(1, $service->send([7, 9], 'Novo chamado', '#1', 1, 'ticket', 'support', 'push-1'));
        self::assertSame(['gestor-9'], $sent->tokens);
    }

    /** app-community#2182: the phone replaces the notification of the request instead of stacking. */
    public function testAndroidPushCarriesTheTagOfTheRequest(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            $this->row(1, ['manager' => ['android' => $this->entry('phone-1', 7)]]),
            $this->row(2, ['crm' => ['web' => $this->entry('browser-1', 7)]]),
        ]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $android = [];
        $fcm = $this->createStub(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(function (...$args) use (&$android) {
            $android[$args[0]] = $args[4];

            return [];
        });

        (new TicketPushService($em, $fcm))->send([7], 'Nova mensagem', 'Oi', 134);

        self::assertSame(['phone-1' => ['tag' => 'conversation-134'], 'browser-1' => []], $android);
    }

    private function row(int $id, array $pushTokens): array
    {
        return ['id' => $id, 'device' => 'device-' . $id, 'metadata' => json_encode(['pushTokens' => $pushTokens])];
    }

    private function entry(string $token, int $peopleId, string $phoneId = ''): array
    {
        return array_filter(['deviceToken' => $token, 'peopleId' => (string) $peopleId, 'phoneId' => $phoneId]);
    }

    /**
     * @param array<string, string> $failures token => FCM error
     * @return array{0: TicketPushService, 1: \stdClass}
     */
    private function service(array $rows, array $failures = [], ?DevicePushTokenService $pushTokens = null, ?CacheItemPoolInterface $cache = null): array
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $sent = new \stdClass();
        $sent->tokens = [];
        $fcm = $this->createStub(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(static function (string $token) use ($sent, $failures) {
            $sent->tokens[] = $token;
            if (isset($failures[$token])) {
                throw new \RuntimeException($failures[$token]);
            }

            return [];
        });

        return [new TicketPushService($em, $fcm, null, null, $pushTokens, $cache), $sent];
    }
}

/** Minimal PSR-6 pool kept in memory: stands in for cache.app across "worker runs". */
final class InMemoryCachePool implements CacheItemPoolInterface
{
    /** @var array<string, CacheItemInterface> */
    private array $items = [];

    public function getItem(string $key): CacheItemInterface
    {
        return $this->items[$key] ?? new InMemoryCacheItem($key);
    }

    public function getItems(array $keys = []): iterable
    {
        return array_map(fn (string $key) => $this->getItem($key), $keys);
    }

    public function hasItem(string $key): bool
    {
        return isset($this->items[$key]);
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->items[$key]);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->items[$item->getKey()] = new InMemoryCacheItem($item->getKey(), $item->get(), true);

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }
}

final class InMemoryCacheItem implements CacheItemInterface
{
    public function __construct(private string $key, private mixed $value = null, private bool $hit = false) {}

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        return $this;
    }

    public function expiresAfter(\DateInterval|int|null $time): static
    {
        return $this;
    }
}
