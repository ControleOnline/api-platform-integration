<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\FirebaseCloudMessagingService;
use ControleOnline\Service\NotificationRecipientPreferencesService;
use ControleOnline\Service\TicketPushService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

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
}
