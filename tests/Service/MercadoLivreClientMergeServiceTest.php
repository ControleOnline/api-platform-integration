<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreBuyerRegistry;
use ControleOnline\Service\MercadoLivre\MercadoLivreClientMergeService;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderBuyerReader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Preview, merge and restore against a real MySQL (php-checks.yml). Needs an EMPTY database:
 * CLIENT_MERGE_TEST_HOST, _USER, _PASSWORD and _DATABASE. Api-platform-integration#361.
 */
final class MercadoLivreClientMergeServiceTest extends TestCase
{
    private const TABLES = ['people', 'orders', 'invoice', 'document', 'email', 'phone', 'address', 'users', 'people_link', 'extra_fields', 'extra_data', 'wallet'];
    /** Person => buyer id that Mercado Livre answers for its orders. */
    private const BUYERS = [
        10 => 500, 11 => 500, 12 => 500, 13 => 501, 20 => 502, 21 => 502, 22 => 503, 23 => 503, 24 => 504, 25 => 504,
        26 => 505, 27 => 505, 28 => 506, 29 => 506, 30 => 507, 31 => 507,
    ];

    private Connection $connection;
    private MercadoLivreClientMergeService $service;
    private MercadoLivreBuyerRegistry $registry;
    private string $dir;
    /** @var list<int> */
    private array $asked = [];

    protected function setUp(): void
    {
        if (!getenv('CLIENT_MERGE_TEST_HOST')) {
            self::markTestSkipped('No MySQL for this test.');
        }
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql', 'charset' => 'utf8mb4', 'host' => getenv('CLIENT_MERGE_TEST_HOST'), 'user' => getenv('CLIENT_MERGE_TEST_USER'),
            'password' => getenv('CLIENT_MERGE_TEST_PASSWORD'), 'dbname' => getenv('CLIENT_MERGE_TEST_DATABASE'),
        ]);
        $this->createData();
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $reader = $this->createStub(MercadoLivreOrderBuyerReader::class);
        $reader->method('buyers')->willReturnCallback(function (int $company, array $orders): array {
            $this->asked[] = count($orders);
            $found = [];
            foreach (array_keys($orders) as $code) {
                $person = intdiv((int) $code, 100);
                if (isset(self::BUYERS[$person])) {
                    $found[$code] = (string) self::BUYERS[$person];
                }
            }

            return $found;
        });
        $this->registry = new MercadoLivreBuyerRegistry($manager);
        $this->service = new MercadoLivreClientMergeService($manager, $reader, $this->registry);
        $this->dir = sys_get_temp_dir() . '/client-merge-' . bin2hex(random_bytes(6));
    }

    public function testPreviewMergesOnlyWhatIsCertainAndWritesNothing(): void
    {
        $before = $this->dump();
        $plan = $this->service->plan(1);
        $summary = $this->service->summarize($plan);

        // 11 has the document, so it is the main one; same name is not a reason to merge (13, 14).
        self::assertSame([['main' => 11, 'repeated' => [10, 12], 'people' => 3, 'orders' => 4]], $plan['merges']);
        self::assertSame(6, $summary['groups_left_out']);
        self::assertSame([
            'com_usuario' => 1, 'documento_diferente' => 1, 'nao_criada_pela_importacao' => 1, 'referenciada_por:wallet.people_id' => 1,
            'vinculo_outra_empresa' => 2,
        ], $summary['left_out_reasons']);
        self::assertSame(8, $summary['buyers']);
        self::assertSame(1, $summary['without_buyer_id']);
        self::assertSame(2, $summary['people_to_merge']);
        self::assertSame($before, $this->dump());
    }

    public function testApplyMovesEverythingIsIdempotentAndRestoreBringsItBack(): void
    {
        $before = $this->dump();
        $result = $this->service->apply(1, $this->dir);
        $after = $this->dump();

        self::assertSame(2, $result['merged_people']);
        self::assertSame(16, $result['identified']);
        self::assertSame('0600', substr(sprintf('%o', fileperms($result['backup'])), -4));
        self::assertSame([11, 11, 11, 11], array_map('intval', $this->connection->fetchFirstColumn('SELECT client_id FROM orders WHERE external_code IN (1000, 1100, 1200, 1201) ORDER BY id')));
        self::assertSame(array_column($before['orders'], 'alter_date'), array_column($after['orders'], 'alter_date'));
        self::assertSame(array_column($before['orders'], 'price'), array_column($after['orders'], 'price'));
        self::assertSame(11, (int) $this->connection->fetchOne('SELECT payer_id FROM invoice WHERE id = 1'));
        self::assertSame(11, (int) $this->connection->fetchOne('SELECT people_id FROM phone WHERE id = 1'));
        self::assertSame(11, (int) $this->connection->fetchOne('SELECT people_id FROM address WHERE id = 1'));
        self::assertSame(count($before['people']), count($after['people']));
        self::assertEquals([10, 12], $this->connection->fetchFirstColumn('SELECT id FROM people WHERE deleted = 1 AND enable = 0 ORDER BY id'));
        self::assertEquals([11], $this->connection->fetchFirstColumn('SELECT people_id FROM people_link WHERE enable = 1 AND people_id IN (10, 11, 12)'));
        // The import finds the main person from now on.
        self::assertSame(11, $this->registry->find('500'));
        self::assertSame(13, $this->registry->find('501'));
        self::assertNull($this->registry->remember(11, '500'));

        $this->asked = [];
        self::assertSame(['identified' => 0, 'merged_people' => 0, 'moved_rows' => [], 'backup' => null], $this->service->apply(1, $this->dir));
        self::assertSame(0, $this->service->summarize($this->service->plan(1))['pending']);
        self::assertSame([1, 1], $this->asked, 'Only the order without an answer is asked again.');
        self::assertSame($after, $this->dump());

        $preview = $this->service->restore($result['backup'], true);
        self::assertSame($preview['in_backup'], $preview['restored']);
        self::assertSame($after, $this->dump());
        $restored = $this->service->restore($result['backup']);
        self::assertSame($restored['in_backup'], $restored['restored']);
        $now = $this->dump();
        unset($before['extra_fields'], $now['extra_fields']);
        self::assertSame($before, $now);
        self::assertSame(['people' => 0, 'rows' => 0, 'links' => 0, 'extra' => 0], $this->service->restore($result['backup'])['restored']);
    }

    public function testRestoreKeepsWhatArrivedLater(): void
    {
        $result = $this->service->apply(1, $this->dir);
        $this->order(99, 11, 1, '9900');
        $this->service->restore($result['backup']);

        self::assertSame(11, (int) $this->connection->fetchOne('SELECT client_id FROM orders WHERE id = 99'));
        self::assertSame(10, (int) $this->connection->fetchOne("SELECT client_id FROM orders WHERE external_code = '1000'"));
    }

    public function testLimitsAndInvalidInputChangeNothing(): void
    {
        $before = $this->dump();
        foreach ([fn () => $this->service->apply(1, $this->dir, 1.0), fn () => $this->service->apply(1, $this->dir, 60.0, 3),
            fn () => $this->service->restore(__FILE__), fn () => $this->service->plan(999)] as $call) {
            try {
                $call();
                self::fail('Accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame($before, $this->dump());
    }

    private function createData(): void
    {
        $c = $this->connection;
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $c->executeStatement("DROP TABLE IF EXISTS $table");
        }
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $person = static fn (string $column): string => "$column INT DEFAULT NULL, FOREIGN KEY ($column) REFERENCES people (id)";
        foreach ([
            "people (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, register_date DATETIME NOT NULL, enable TINYINT(1) NOT NULL, deleted TINYINT(1) NOT NULL DEFAULT 0, deleted_at DATETIME DEFAULT NULL)",
            "orders (id INT PRIMARY KEY, external_code VARCHAR(50), order_type VARCHAR(20), app TEXT, operational_snapshot JSON, order_date DATETIME,
                alter_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, price DECIMAL(15,2), provider_id INT, {$person('client_id')}, {$person('payer_people_id')})",
            "invoice (id INT PRIMARY KEY, {$person('payer_id')}, {$person('receiver_id')})",
            "document (id INT PRIMARY KEY, document BIGINT, document_type_id INT, {$person('people_id')}, UNIQUE (document_type_id, people_id))",
            "email (id INT PRIMARY KEY, email VARCHAR(50), {$person('people_id')})",
            "phone (id INT PRIMARY KEY, phone INT, {$person('people_id')})",
            "address (id INT PRIMARY KEY, number INT, street_id INT, complement VARCHAR(50), {$person('people_id')})",
            "users (id INT PRIMARY KEY, {$person('people_id')})",
            "wallet (id INT PRIMARY KEY, {$person('people_id')})",
            "people_link (id INT AUTO_INCREMENT PRIMARY KEY, link_type SET('client','employee'), enable TINYINT(1) NOT NULL, {$person('company_id')}, {$person('people_id')}, UNIQUE (company_id, people_id, link_type))",
            "extra_fields (id INT AUTO_INCREMENT PRIMARY KEY, field_name VARCHAR(50), field_type VARCHAR(20), context VARCHAR(50), required TINYINT(1) NOT NULL, field_configs LONGTEXT, UNIQUE (field_name, field_type, context))",
            "extra_data (id INT AUTO_INCREMENT PRIMARY KEY, extra_fields_id INT, entity_id INT, entity_name VARCHAR(60), data_value VARCHAR(255), source VARCHAR(64),
                UNIQUE (extra_fields_id, entity_id, entity_name, data_value), FOREIGN KEY (extra_fields_id) REFERENCES extra_fields (id))",
        ] as $table) {
            $c->executeStatement("CREATE TABLE $table ENGINE=InnoDB");
        }
        foreach ([1, 2, ...array_keys(self::BUYERS), 14] as $id) {
            // 29 was registered long before its order: not created by the import.
            $c->insert('people', ['id' => $id, 'name' => 'SAME NAME', 'register_date' => $id === 29 ? '2026-01-01 08:00:00' : '2026-12-15 10:00:00', 'enable' => 0]);
            if ($id > 2) {
                $this->order($id, $id, 1, $id . '00');
                $c->insert('people_link', ['company_id' => 1, 'people_id' => $id, 'link_type' => 'client', 'enable' => 1]);
            }
        }
        $this->order(50, 12, 1, '1201');
        $c->insert('document', ['id' => 1, 'document' => 1, 'document_type_id' => 3, 'people_id' => 11]);
        $c->insert('invoice', ['id' => 1, 'payer_id' => 10, 'receiver_id' => 1]);
        $c->insert('phone', ['id' => 1, 'phone' => 1, 'people_id' => 12]);
        $c->insert('email', ['id' => 1, 'email' => 'test@example.com', 'people_id' => 10]);
        $c->insert('address', ['id' => 1, 'number' => 1, 'street_id' => 1, 'people_id' => 12]);
        // Doubts: user, different documents, link with another company, order of another company, not imported, wallet.
        $c->insert('users', ['id' => 1, 'people_id' => 20]);
        $c->insert('document', ['id' => 2, 'document' => 2, 'document_type_id' => 3, 'people_id' => 22]);
        $c->insert('document', ['id' => 3, 'document' => 3, 'document_type_id' => 3, 'people_id' => 23]);
        $c->insert('people_link', ['company_id' => 2, 'people_id' => 25, 'link_type' => 'client', 'enable' => 1]);
        $this->order(60, 26, 2, '2699');
        $c->insert('wallet', ['id' => 1, 'people_id' => 31]);
    }

    private function order(int $id, int $client, int $provider, string $code): void
    {
        $this->connection->insert('orders', [
            'id' => $id, 'external_code' => $code, 'order_type' => 'sale', 'app' => 'MercadoLivre', 'order_date' => '2026-12-10 09:00:00', 'alter_date' => '2026-12-15 10:00:05',
            'operational_snapshot' => json_encode(['appliedAt' => '2026-12-15T10:00:01-03:00']), 'price' => $id, 'provider_id' => $provider, 'client_id' => $client, 'payer_people_id' => $client,
        ]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function dump(): array
    {
        $dump = [];
        foreach (self::TABLES as $table) {
            $dump[$table] = $this->connection->fetchAllAssociative("SELECT * FROM $table ORDER BY id");
        }

        return $dump;
    }
}
