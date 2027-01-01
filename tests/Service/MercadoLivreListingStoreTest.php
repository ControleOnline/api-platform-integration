<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreListingStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** One product, many Mercado Livre listings (app-community#2343). */
final class MercadoLivreListingStoreTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, product TEXT, sku TEXT, active INTEGER, company_id INTEGER)');
        $this->db->executeStatement('CREATE TABLE extra_fields (id INTEGER PRIMARY KEY, field_name TEXT, context TEXT)');
        $this->db->executeStatement('CREATE TABLE extra_data (id INTEGER PRIMARY KEY, extra_fields_id INTEGER, entity_id INTEGER, entity_name TEXT, data_value TEXT, source TEXT)');
        $this->createListingTable();
        foreach ([1 => 'id', 2 => 'user_product_id', 3 => 'merged_into', 4 => 'logistic_type'] as $id => $name) {
            $this->db->insert('extra_fields', ['id' => $id, 'field_name' => $name, 'context' => 'MercadoLivre']);
        }
        $this->db->insert('extra_fields', ['id' => 9, 'field_name' => 'ncm', 'context' => 'Fiscal']);
        foreach ([10 => 1, 11 => 0, 12 => 0, 13 => 1, 14 => 0] as $id => $active) {
            $this->db->insert('product', ['id' => $id, 'product' => 'P' . $id, 'active' => $active, 'company_id' => 7]);
        }
        $this->extra(10, 1, 'MLB100');
        foreach ([11, 12] as $duplicate) {
            $this->extra($duplicate, 1, 'MLB' . $duplicate . '0');
            $this->extra($duplicate, 2, 'MLBU' . $duplicate);
            $this->extra($duplicate, 3, '10');
        }
        $this->extra(11, 4, 'fulfillment');
        $this->extra(11, 9, '12345678');
        $this->extra(13, 3, '10'); // active: left alone
        $this->extra(14, 3, '10'); // no listing id: left alone
    }

    public function testHoldersListsWhatWouldMoveWithoutWriting(): void
    {
        $holders = $this->store()->holders(7);

        self::assertSame([11, 12, 13, 14], array_column($holders, 'product_id'));
        self::assertSame([null, null, 'active_product', 'missing_listing_id'], array_column($holders, 'skip'));
        self::assertSame('MLB110', $holders[0]['item_id']);
        self::assertSame(10, $holders[0]['main']);
        self::assertSame(['id', 'user_product_id', 'logistic_type'], array_keys($holders[0]['fields']));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM mercadolivre_listing'));
    }

    public function testMovedListingsResolveToTheMainProduct(): void
    {
        $store = $this->store();
        $store->move(7, 11, 10);
        $store->move(7, 12, 10);

        self::assertSame(10, $store->productIdByItem('MLB110'));
        self::assertSame(10, $store->productIdByItem('MLB120', 7));
        self::assertNull($store->productIdByItem('MLB120', 8));
        self::assertSame(['MLB110', 'MLB120'], $store->itemsByProduct(10));
        self::assertSame('MLBU11', $store->data(10, 'MLB110')['user_product_id']);
        self::assertSame('fulfillment', $store->data(10, 'MLB110')['logistic_type']);
        self::assertSame(10, $store->mainOfOrigin(11));
        // Only the other context stays on the duplicate.
        self::assertSame(['9'], array_map('strval', $this->db->fetchFirstColumn('SELECT extra_fields_id FROM extra_data WHERE entity_id IN (11, 12)')));

        $linked = $store->withAdditional([['product_id' => 10, 'item_id' => 'MLB100']], 7);
        self::assertSame(['MLB100', 'MLB110', 'MLB120'], array_column($linked, 'item_id'));
        self::assertSame([10, 10, 10], array_column($linked, 'product_id'));
    }

    public function testEachListingKeepsItsOwnData(): void
    {
        $store = $this->store();
        $store->move(7, 11, 10);
        $store->move(7, 12, 10);

        $store->update(10, 'MLB110', ['stock_pushed_at' => '2027-01-01', 'logistic_type' => '']);

        self::assertSame('2027-01-01', $store->data(10, 'MLB110')['stock_pushed_at']);
        self::assertArrayNotHasKey('logistic_type', $store->data(10, 'MLB110'));
        self::assertArrayNotHasKey('stock_pushed_at', $store->data(10, 'MLB120'));
    }

    public function testRestoreBringsTheLinkBackToTheDuplicate(): void
    {
        $before = $this->db->fetchAllAssociative('SELECT * FROM extra_data ORDER BY id');
        $store = $this->store();
        $records = [$store->move(7, 11, 10), $store->move(7, 12, 10)];

        // Through JSON, as the backup file keeps it.
        foreach (array_reverse(json_decode(json_encode($records), true)) as $record) {
            $store->restore($record);
        }

        self::assertEquals($before, $this->db->fetchAllAssociative('SELECT * FROM extra_data ORDER BY id'));
        self::assertSame([], $store->itemsByProduct(10));
    }

    public function testAdditionalListingsFollowTheProductIntoAnotherOne(): void
    {
        $store = $this->store();
        $store->move(7, 11, 10);

        $ids = $store->repoint(10, 13);
        self::assertSame(13, $store->productIdByItem('MLB110'));
        $store->repointBack($ids, 10);
        self::assertSame(10, $store->productIdByItem('MLB110'));
    }

    public function testReadsAreEmptyBeforeTheMigration(): void
    {
        $this->db->executeStatement('DROP TABLE mercadolivre_listing');

        self::assertNull($this->store()->productIdByItem('MLB110'));
        self::assertSame([], $this->store()->itemsByProduct(10));
        self::assertSame([], $this->store()->listings(7));
        self::assertNull($this->store()->mainOfOrigin(11));
    }

    private function createListingTable(): void
    {
        $this->db->executeStatement('CREATE TABLE mercadolivre_listing (id INTEGER PRIMARY KEY, company_id INTEGER, product_id INTEGER,
            item_id TEXT, origin_product_id INTEGER, data TEXT, created_at TEXT, updated_at TEXT, UNIQUE (company_id, item_id))');
    }

    private function extra(int $product, int $field, string $value): void
    {
        $this->db->insert('extra_data', ['extra_fields_id' => $field, 'entity_id' => $product, 'entity_name' => 'Product', 'data_value' => $value, 'source' => 'mercadolivre']);
    }

    private function store(): MercadoLivreListingStore
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->db);

        return new MercadoLivreListingStore($manager);
    }
}
