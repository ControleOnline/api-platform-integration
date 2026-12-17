<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MarketplaceClientLinkService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#357 */
final class MarketplaceClientLinkServiceTest extends TestCase
{
    private Connection $connection;
    private MarketplaceClientLinkService $service;
    private string $dir;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('No SQLite.');
        }
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT, deleted INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE orders (id INTEGER PRIMARY KEY, provider_id INTEGER, client_id INTEGER, app TEXT, order_type TEXT)');
        $this->connection->executeStatement('CREATE TABLE people_link (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, people_id INTEGER, link_type TEXT,
            enable INTEGER NOT NULL, comission REAL NOT NULL, minimum_comission REAL NOT NULL, closing_period TEXT NOT NULL, payment_term_days INTEGER NOT NULL)');
        // 1 and 2 are companies; 14 is deleted; 15 only bought elsewhere; 16 only has a cart.
        foreach ([1, 2, 10, 11, 12, 13, 14, 15, 16] as $id) {
            $this->connection->insert('people', ['id' => $id, 'name' => 'P' . $id, 'deleted' => $id === 14 ? 1 : 0]);
        }
        foreach ([
            [1, 10, 'MercadoLivre', 'sale'], [1, 10, 'MercadoLivre', 'sale'], [1, 11, 'MercadoLivre', 'sale'], [1, 12, 'MercadoLivre', 'sale'],
            [1, 13, 'POS', 'sale'], [1, 14, 'MercadoLivre', 'sale'], [2, 15, 'MercadoLivre', 'sale'], [1, 16, 'MercadoLivre', 'cart'],
            [1, 1, 'MercadoLivre', 'sale'], [1, null, 'MercadoLivre', 'sale'],
        ] as [$provider, $client, $app, $type]) {
            $this->connection->insert('orders', ['provider_id' => $provider, 'client_id' => $client, 'app' => $app, 'order_type' => $type]);
        }
        $this->addLink(1, 11, 'client');
        $this->addLink(1, 12, 'employee');
        $this->addLink(2, 10, 'client');

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $this->service = new MarketplaceClientLinkService($manager);
        $this->dir = sys_get_temp_dir() . '/client-links-' . bin2hex(random_bytes(6));
    }

    public function testPlanListsOnlyBuyersWithoutTheClientLink(): void
    {
        self::assertSame([
            'orders' => 7, 'orders_without_client' => 1, 'buyers' => 5, 'already_linked' => 1, 'deleted_people' => 1, 'own_company' => 1, 'pending' => [10, 12],
        ], $this->service->plan(1, 'MercadoLivre'));
        self::assertCount(3, $this->links());
    }

    public function testApplyIsIdempotentAndRestoreRemovesOnlyWhatItCreated(): void
    {
        $people = $this->connection->fetchAllAssociative('SELECT * FROM people');
        $before = $this->links();

        $result = $this->service->apply(1, 'MercadoLivre', $this->dir);

        self::assertSame(2, $result['created']);
        self::assertSame('0600', substr(sprintf('%o', fileperms($result['backup'])), -4));
        self::assertSame([], $this->service->plan(1, 'MercadoLivre')['pending']);
        self::assertCount(5, $this->links());
        self::assertSame($people, $this->connection->fetchAllAssociative('SELECT * FROM people'));
        self::assertSame(['created' => 0, 'backup' => null], $this->service->apply(1, 'MercadoLivre', $this->dir));

        $this->addLink(1, 13, 'client');
        self::assertSame(2, $this->service->restore($result['backup'], true)['removed']);
        self::assertCount(6, $this->links());
        self::assertSame(['dry_run' => false, 'in_backup' => 2, 'removed' => 2, 'not_found' => 0], $this->service->restore($result['backup']));
        self::assertSame($before, array_slice($this->links(), 0, 3));
        self::assertCount(4, $this->links());
        self::assertSame(0, $this->service->restore($result['backup'])['removed']);
    }

    public function testUnknownCompanyAndInvalidBackupAreRefused(): void
    {
        try {
            $this->service->restore(__FILE__);
            self::fail('Invalid backup accepted.');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->service->plan(999, 'MercadoLivre');
    }

    private function addLink(int $company, int $people, string $type): void
    {
        $this->connection->insert('people_link', ['company_id' => $company, 'people_id' => $people, 'link_type' => $type, 'enable' => 1,
            'comission' => 0, 'minimum_comission' => 0, 'closing_period' => 'monthly', 'payment_term_days' => 0]);
    }

    /** @return list<array<string, mixed>> */
    private function links(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM people_link ORDER BY id');
    }
}
