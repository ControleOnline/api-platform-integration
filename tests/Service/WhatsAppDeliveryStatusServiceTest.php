<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\WhatsAppCloudPayloadParser;
use ControleOnline\Service\WhatsAppDeliveryStatusService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Delivery ticks of the messages sent to the customer (app-community#1783). */
final class WhatsAppDeliveryStatusServiceTest extends TestCase
{
    public function testParsesMetaStatuses(): void
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'statuses' => [
                ['id' => 'wamid.A', 'status' => 'delivered', 'recipient_id' => '5511'],
                ['id' => 'wamid.A', 'status' => 'READ'],
                ['status' => 'sent'],
            ],
        ]]]]]];

        self::assertSame([['id' => 'wamid.A', 'status' => 'delivered'], ['id' => 'wamid.A', 'status' => 'read']], WhatsAppCloudPayloadParser::statuses($payload));
        self::assertSame([], WhatsAppCloudPayloadParser::messages($payload), 'statuses are not customer messages');
    }

    public function testStatusOnlyMovesForward(): void
    {
        self::assertTrue(WhatsAppDeliveryStatusService::advances(null, 'sent'));
        self::assertTrue(WhatsAppDeliveryStatusService::advances('sent', 'read'));
        self::assertFalse(WhatsAppDeliveryStatusService::advances('read', 'delivered'), 'late "delivered" after "read"');
        self::assertTrue(WhatsAppDeliveryStatusService::advances('delivered', 'failed'));
        self::assertFalse(WhatsAppDeliveryStatusService::advances('failed', 'read'));
        self::assertFalse(WhatsAppDeliveryStatusService::advances('sent', 'deleted'));
    }

    public function testWebhookStatusUpdatesTheInteraction(): void
    {
        $updates = [];
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['id' => 42, 'task_id' => 64, 'delivery_status' => 'sent']);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $params) use (&$updates) {
            $updates[] = $params;

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);

        $updated = (new WhatsAppDeliveryStatusService($em))->apply([['id' => 'wamid.A', 'status' => 'read'], ['id' => 'wamid.A', 'status' => 'bogus']]);

        self::assertSame(1, $updated);
        self::assertSame([['read', 42]], $updates);
    }
}
