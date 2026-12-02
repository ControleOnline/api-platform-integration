<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\FirebaseCloudMessagingService;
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
        $connection->method('fetchFirstColumn')->willReturn([
            json_encode(['pushTokens' => ['manager' => ['android' => ['deviceToken' => 'phone-1', 'peopleId' => '7']]]]),
            json_encode(['pushTokens' => ['crm' => ['web' => ['deviceToken' => 'browser-1', 'peopleId' => '7']]]]),
            json_encode(['pushTokens' => ['crm' => ['web' => ['deviceToken' => 'other', 'peopleId' => '8']]]]),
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
}
