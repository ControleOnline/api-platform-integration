<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\NotificationRecipientPreferencesService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Real senders read the recipient's saved preferences (api-platform-integration#375). */
final class NotificationRecipientPreferencesServiceTest extends TestCase
{
    private Connection $connection;
    private NotificationRecipientPreferencesService $service;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('No SQLite.');
        }
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE extra_fields (id INTEGER PRIMARY KEY, field_name TEXT, field_type TEXT, context TEXT)');
        $this->connection->executeStatement('CREATE TABLE extra_data (id INTEGER PRIMARY KEY AUTOINCREMENT, extra_fields_id INTEGER, entity_id TEXT, entity_name TEXT, data_value TEXT)');
        $this->connection->insert('extra_fields', ['id' => 1, 'field_name' => 'notificationPreferences', 'field_type' => 'text', 'context' => 'notifications']);
        $this->connection->insert('extra_fields', ['id' => 2, 'field_name' => 'notificationPreferences', 'field_type' => 'text', 'context' => 'other']);

        // 7: ticket push off; 8: escalation off as a whole; 9: order e-mail off; 10: nothing saved.
        $this->save(7, ['ticket' => ['channels' => ['push' => false]]]);
        $this->save(8, ['ticketEscalation' => ['enabled' => false]]);
        $this->save(9, ['order' => ['channels' => ['email' => false]]]);
        // Same field in another context must not count.
        $this->connection->insert('extra_data', ['extra_fields_id' => 2, 'entity_id' => '10', 'entity_name' => 'People', 'data_value' => json_encode(['ticket' => ['enabled' => false]])]);

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $this->service = new NotificationRecipientPreferencesService($manager);
    }

    public function testFiltersRecipientsByTypeAndChannelWithEverythingOnByDefault(): void
    {
        self::assertSame([8, 9, 10], $this->service->filterPeople([7, 8, 9, 10, 0, '8'], 'ticket', 'push'));
        self::assertSame([7, 9, 10], $this->service->filterPeople([7, 8, 9, 10], 'ticketEscalation', 'push'));
        self::assertSame([7, 8, 9, 10], $this->service->filterPeople([7, 8, 9, 10], 'order', 'push'));
        self::assertSame([7, 8, 10], $this->service->filterPeople([7, 8, 9, 10], 'order', 'email'));
        self::assertFalse($this->service->isEnabled(7, 'ticket', 'push'));
        self::assertTrue($this->service->isEnabled(7, 'ticket', 'whatsapp'));
        self::assertTrue($this->service->isEnabled(10, 'ticket', 'push'));
        self::assertTrue($this->service->isEnabled(0, 'ticket', 'push'));
    }

    public function testNewestRowWins(): void
    {
        $this->save(7, ['ticket' => ['channels' => ['push' => true]]]);

        self::assertTrue($this->service->isEnabled(7, 'ticket', 'push'));
    }

    public function testCachesPerRequestUntilReset(): void
    {
        self::assertFalse($this->service->isEnabled(7, 'ticket', 'push'));
        $this->connection->executeStatement('DELETE FROM extra_data');
        self::assertFalse($this->service->isEnabled(7, 'ticket', 'push'), 'Served from the request cache.');

        $this->service->reset();
        self::assertTrue($this->service->isEnabled(7, 'ticket', 'push'));
    }

    public function testReadFailureKeepsSending(): void
    {
        $this->connection->executeStatement('DROP TABLE extra_data');

        self::assertSame([7, 8], $this->service->filterPeople([7, 8], 'ticket', 'push'));
    }

    private function save(int $peopleId, array $preferences): void
    {
        $this->connection->insert('extra_data', [
            'extra_fields_id' => 1,
            'entity_id' => (string) $peopleId,
            'entity_name' => 'People',
            'data_value' => json_encode($preferences),
        ]);
    }
}
