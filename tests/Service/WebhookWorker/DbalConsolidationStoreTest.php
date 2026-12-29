<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\DbalConsolidationStore;
use ControleOnline\Service\WebhookWorker\WebhookConsolidationCleanupRoutine;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

// The real interface lives in controleonline/common (not installed in the pure-service CI).
if (!interface_exists(\ControleOnline\Service\MaintenanceRoutineInterface::class)) {
    eval('namespace ControleOnline\\Service; interface MaintenanceRoutineInterface { public function key(): string; public function title(): string; public function description(): string; public function run(): array; }');
}

/** Consolidation in the central database + its cleanup routine (SQLite stands in for MySQL). */
final class DbalConsolidationStoreTest extends TestCase
{
    private function store(): DbalConsolidationStore
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new DbalConsolidationStore($em);
    }

    public function testRecordIsIdempotentPerProviderAndEvent(): void
    {
        $store = $this->store();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');

        self::assertFalse($store->has('ifood', str_repeat('a', 64)));
        $store->record('ifood', str_repeat('a', 64), ConsolidationStore::DONE, 202, 1, $now, null, null, $now);
        $store->record('ifood', str_repeat('a', 64), ConsolidationStore::DONE, 202, 1, $now, null, null, $now); // no exception
        self::assertTrue($store->has('ifood', str_repeat('a', 64)));
        self::assertFalse($store->has('uber', str_repeat('a', 64)));
    }

    public function testPurgeKeepsRecentAndDeadLongerThanDone(): void
    {
        $store = $this->store();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        $store->record('ifood', str_repeat('1', 64), ConsolidationStore::DONE, 202, 1, $now, null, null, $now->modify('-10 days'));
        $store->record('ifood', str_repeat('2', 64), ConsolidationStore::DONE, 202, 1, $now, null, null, $now->modify('-1 day'));
        $store->record('uber', str_repeat('3', 64), ConsolidationStore::DEAD, 401, 10, $now, 'bad', '{}', $now->modify('-10 days'));
        $store->record('uber', str_repeat('4', 64), ConsolidationStore::DEAD, 401, 10, $now, 'bad', '{}', $now->modify('-100 days'));

        $deleted = $store->purge($now->modify('-7 days'), $now->modify('-90 days'), 100);

        self::assertSame(2, $deleted);
        self::assertFalse($store->has('ifood', str_repeat('1', 64)));
        self::assertTrue($store->has('ifood', str_repeat('2', 64)));
        self::assertTrue($store->has('uber', str_repeat('3', 64)), 'dead events are kept for 90 days');
        self::assertFalse($store->has('uber', str_repeat('4', 64)));
    }

    public function testDeadRowsAreListedAndResolvedForReplay(): void
    {
        $store = $this->store();
        $t = new \DateTimeImmutable('2026-12-29 10:00:00');
        $store->record('ifood', str_repeat('6', 64), ConsolidationStore::DEAD, 401, 10, $t->modify('-2 hours'), 'bad', '{"path":"/webhook/ifood"}', $t);
        $store->record('ifood', str_repeat('7', 64), ConsolidationStore::DEAD, 500, 10, $t->modify('-10 minutes'), 'boom', '{"path":"/webhook/ifood"}', $t);
        $store->record('uber', str_repeat('8', 64), ConsolidationStore::DEAD, 401, 10, $t, 'bad', '{"path":"/webhook/uber"}', $t);
        $store->record('ifood', str_repeat('9', 64), ConsolidationStore::DONE, 202, 1, $t, null, null, $t);

        self::assertCount(3, $store->dead(null, null, 10));
        $ifood = $store->dead('ifood', null, 10);
        self::assertSame([str_repeat('6', 64), str_repeat('7', 64)], array_column($ifood, 'id'), 'oldest first, done rows excluded');
        self::assertSame('{"path":"/webhook/ifood"}', $ifood[0]['payload']);
        self::assertSame([str_repeat('7', 64)], array_column($store->dead('ifood', $t->modify('-1 hour'), 10), 'id'), '--since filters by received_at');

        $store->resolveDead('ifood', str_repeat('6', 64), ConsolidationStore::DONE, 202, 11, null, $t);
        $store->resolveDead('ifood', str_repeat('7', 64), ConsolidationStore::DEAD, 404, 11, 'still bad', $t);
        self::assertSame([str_repeat('7', 64)], array_column($store->dead('ifood', null, 10), 'id'));
        self::assertSame(11, $store->dead('ifood', null, 10)[0]['attempts']);
        self::assertTrue($store->has('ifood', str_repeat('6', 64)), 'replayed row stays as done (idempotence key kept)');
    }

    public function testMaintenanceRoutine(): void
    {
        $store = $this->store();
        $routine = new WebhookConsolidationCleanupRoutine($store);
        $old = new \DateTimeImmutable('-30 days');
        $store->record('github', str_repeat('5', 64), ConsolidationStore::DONE, 200, 1, $old, null, null, $old);

        self::assertSame('webhook_consolidation_cleanup', $routine->key());
        self::assertSame(['deleted' => 1], $routine->run());
    }
}
