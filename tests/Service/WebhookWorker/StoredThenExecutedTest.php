<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Status;
use ControleOnline\Message\SendIntegrationMessage;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookIntegrationScope;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

require_once __DIR__ . '/WebhookConsumerTest.php';

/**
 * Kim's flow (31/12/2026): the event is written to MySQL (`integration`), leaves Firebase at once and is executed
 * from the table. The real IntegrationService runs over rows in memory.
 */
final class StoredThenExecutedTest extends TestCase
{
    /** @var array<int, Integration> */
    private array $rows = [];
    /** @var list<int> rows announced to Messenger */
    private array $messages = [];
    /** @var list<string> */
    private array $log = [];
    private bool $commitFails = false;
    private bool $flushFails = false;
    /** @var list<array> parameters of the plain SQL updates */
    private array $updates = [];
    /** @var list<array{0: int, 1: bool}> delay in ms, last one */
    private array $delayed = [];
    private bool $locked = false;
    private bool $recent = true;
    private array $counted = [];
    /** @var \Closure(Integration): void */
    private \Closure $handler;

    protected function setUp(): void
    {
        $this->handler = static function (): void {
        };
    }

    public function testTheEventLeavesFirebaseAsSoonAsTheRowIsCommittedAndIsExecutedLater(): void
    {
        $service = $this->service();

        $result = $this->batch($service);
        self::assertSame(['delete', ['domain' => 'api', 'rows' => [1]]], [$result['action'], $result['execute']]);
        self::assertSame(['queued 1', 'committed', 'consolidated done'], $this->log, 'nothing executed yet');
        self::assertSame([1], $this->messages, 'Messenger executes it at once');
        self::assertSame(IntegrationService::EXECUTION_BUSY, $service->webhookRowState(1));
        self::assertNotContains('executed 1', $this->log, 'waiting never executes: there is an HTTP request there');

        $service->executeIntegration($this->rows[1]);
        self::assertSame(IntegrationService::EXECUTION_DONE, $service->webhookRowState(1));
        $service->executeIntegration($this->rows[1]);
        self::assertSame(1, count(array_keys($this->log, 'executed 1', true)), 'never twice');
    }

    public function testRowThatDidNotCommitKeepsTheEvent(): void
    {
        $this->commitFails = true;
        $store = new MemConsolidation();

        self::assertSame('keep', $this->batch($this->service(), $store)['action']);
        self::assertSame([], $store->rows);
    }

    public function testLostAnswerNeverWritesASecondRow(): void
    {
        $service = $this->service();
        $this->batch($service, new MemConsolidation());
        // The worker did not get the answer and nothing was consolidated: the same event comes again.
        $again = $this->batch($service, new MemConsolidation());
        self::assertSame(['delete', [1]], [$again['action'], $again['execute']['rows']]);
        self::assertCount(1, $this->rows);
    }

    public function testDeployDuringTheExecutionUsesNoRetry(): void
    {
        $deploying = true;
        $this->handler = static function () use (&$deploying): void {
            if ($deploying) {
                throw new \Error("Failed opening required '/api/var/cache/prod/ContainerX/getYService.php' (include_path='.')");
            }
        };
        $service = $this->service();
        $this->batch($service);
        for ($i = 0; $i < 15; ++$i) {
            $service->executeIntegration($this->rows[1]);
            self::assertSame(['open', 0], [$this->rows[1]->getStatus()->getStatus(), $this->rows[1]->getRetry()]);
        }
        $deploying = false;
        $service->executeIntegration($this->rows[1]);
        self::assertSame('closed', $this->rows[1]->getStatus()->getStatus());
    }

    public function testDefinitiveFailureEndsAsErrorWithTheBody(): void
    {
        $this->handler = static fn () => throw new \RuntimeException('broken');
        $service = $this->service();
        $this->batch($service);
        for ($i = 0; $i < 4; ++$i) {
            $service->executeIntegration($this->rows[1]);
        }
        self::assertSame('error', $this->rows[1]->getStatus()->getStatus());
        self::assertSame('{"id":"order-1"}', $this->rows[1]->getBody());
        $service->executeIntegration($this->rows[1]);
        self::assertSame(4, count(array_keys($this->log, 'executed 1', true)), 'not executed any more');
    }

    /** Real case of the iFood PLACED: after the failure the entity manager refuses every flush. */
    public function testFailureThatCannotBeRecordedDoesNotStayInProcessing(): void
    {
        $this->handler = function (): void {
            $this->flushFails = true;
            throw new \RuntimeException('not allowed');
        };
        $service = $this->service();
        $this->batch($service);
        $service->executeIntegration($this->rows[1]);

        self::assertSame([['pending', 'error', 1]], $this->updates);
    }

    public function testDeployThatBreaksTheRecordingReopensTheRow(): void
    {
        $this->handler = function (): void {
            $this->flushFails = true;
            throw new \Error('Class "ControleOnline\\Service\\X" not found');
        };
        $service = $this->service();
        $this->batch($service);
        $service->executeIntegration($this->rows[1]);

        self::assertSame([['open', 'open', 1]], $this->updates);
    }

    public function testTheRowCarriesTheMessagesThatResumeItWithoutAnyCron(): void
    {
        $this->batch($this->service());

        self::assertSame([[180_000, false], [1_200_000, false], [7_200_000, true]], $this->delayed);
    }

    public function testRowOfADeadProcessIsResumedWithoutUsingARetry(): void
    {
        $service = $this->service();
        $this->batch($service);
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));

        $service->executeIntegration($this->rows[1]);
        self::assertSame(['closed', 0], [$this->rows[1]->getStatus()->getStatus(), $this->rows[1]->getRetry()]);
        $service->executeIntegration($this->rows[1]);
        self::assertSame(1, count(array_keys($this->log, 'executed 1', true)), 'a finished row ignores the other messages');
    }

    public function testTheAnswerIsTheRealStateOfTheRow(): void
    {
        $service = $this->service();
        $this->batch($service);
        $this->handler = static fn () => throw new \RuntimeException('iFood is down');
        $service->executeIntegration($this->rows[1]);
        self::assertSame(IntegrationService::EXECUTION_RETRY, $service->webhookRowState(1));
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));
        self::assertSame(IntegrationService::EXECUTION_BUSY, $service->webhookRowState(1));
        $this->rows[1]->setStatus($this->rowStatus('pending', 'error'));
        self::assertSame(IntegrationService::EXECUTION_FAILED, $service->webhookRowState(1));
    }

    public function testStoppedRowsAreCountedWithoutTheKnownOnes(): void
    {
        self::assertSame(3, $this->service()->countStoppedWebhookRows(15, [[922668, 975786]]));
        [$sql, $parameters] = $this->counted;
        self::assertStringContainsString('INTERVAL 15 MINUTE', $sql);
        self::assertStringEndsWith('AND id NOT BETWEEN ? AND ?', $sql);
        self::assertSame([922668, 975786], array_slice($parameters, -2));
        self::assertSame(substr_count($sql, '?'), count($parameters));
    }

    public function testRowStillRunningIsNeverTouched(): void
    {
        $service = $this->service();
        $this->batch($service);
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));
        $this->locked = true;

        $service->executeIntegration($this->rows[1]);
        self::assertSame('processing', $this->rows[1]->getStatus()->getStatus());
    }

    public function testRowThatKeepsKillingItsProcessEndsAsError(): void
    {
        $service = $this->service();
        $this->batch($service);
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));

        $service->executeIntegration($this->rows[1], true);
        self::assertSame('error', $this->rows[1]->getStatus()->getStatus());
        self::assertNotContains('executed 1', $this->log);
    }

    /** The 48 iFood rows stuck since 19/12 (ids 922668 to 975786) must stay exactly as they are. */
    public function testOldRowStuckInProcessingIsNeverExecutedNorChanged(): void
    {
        $service = $this->service();
        $this->batch($service);
        $stuck = $this->rowStatus('pending', 'processing');
        $this->rows[1]->setStatus($stuck);
        $this->recent = false;

        $service->executeIntegration($this->rows[1]);
        $service->executeIntegration($this->rows[1], true);
        self::assertSame(IntegrationService::EXECUTION_BUSY, $service->webhookRowState(1));
        self::assertSame($stuck, $this->rows[1]->getStatus());
        self::assertNotContains('executed 1', $this->log);
        self::assertSame([], $this->updates);
    }

    public function testOtherQueuesAreNotResumed(): void
    {
        $service = $this->service();
        $service->addIntegration('{}', 'McpChat');
        self::assertSame([], $this->delayed);
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));
        $service->executeIntegration($this->rows[1]);

        self::assertSame('processing', $this->rows[1]->getStatus()->getStatus());
    }

    public function testMessageQueuedByTheOldVersionStillWorks(): void
    {
        $class = SendIntegrationMessage::class;
        $old = unserialize(sprintf('O:%d:"%s":1:{s:13:"integrationId";i:9;}', strlen($class), $class));

        self::assertSame([9, false], [$old->integrationId, $old->isLastResume()]);
    }

    public function testRefusedEventWritesNothing(): void
    {
        $result = $this->batch($this->service(), null, 401);

        self::assertSame(['retry', 401], [$result['action'], $result['status']]);
        self::assertSame([], $this->rows);
    }

    public function testOutsideAWebhookTheRowHasNoKey(): void
    {
        $this->service()->addIntegration('{}', 'Asaas');

        self::assertNull($this->rows[1]->getHeaders());
        self::assertSame([1], $this->messages, 'received directly by the API: Messenger executes it at once');
    }

    /** One event through BatchProcessor -> kernel (handler that queues one row). */
    private function batch(IntegrationService $service, ?MemConsolidation $store = null, int $status = 202): array
    {
        $kernel = new class($service, $status) implements HttpKernelInterface {
            public function __construct(private IntegrationService $service, private int $status)
            {
            }

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                if ($this->status < 300) {
                    $this->service->addIntegration($request->getContent(), 'Asaas');
                }

                return new Response('', $this->status);
            }
        };
        $store ??= new MemConsolidation();
        $answer = (new BatchProcessor($store))->process([[
            'provider' => 'asaas', 'id' => 'event-a', 'method' => 'POST', 'path' => '/webhook/asaas/return/42', 'body' => '{"id":"order-1"}',
        ]], new KernelWebhookDispatcher($kernel, 'https://api'), static function (): void {
        });
        foreach ($store->rows as $row) {
            $this->log[] = 'consolidated ' . $row['status'];
        }
        self::assertFalse(WebhookIntegrationScope::isActive());

        return $answer['results'][0];
    }

    private function rowStatus(string $real, string $name): Status
    {
        $status = $this->createStub(Status::class);
        $status->method('getStatus')->willReturn($name);
        $status->method('getRealStatus')->willReturn($real);
        $status->method('getId')->willReturn($name);

        return $status;
    }

    private function service(): IntegrationService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Integration => $this->rows[$id] ?? null);

        $connection = $this->createStub(Connection::class);
        $connection->method('commit')->willReturnCallback(function (): void {
            if ($this->commitFails) {
                throw new \RuntimeException('commit failed');
            }
            $this->log[] = 'committed';
        });
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                return $this->locked ? 0 : 1;
            }
            if (str_contains($sql, 'COUNT(*)')) {
                $this->counted = [$sql, $params];

                return 3;
            }
            if (str_contains($sql, 'INTERVAL 3 HOUR')) {
                return $this->recent ? 1 : false;
            }
            foreach ($this->rows as $id => $row) {
                if ((json_decode((string) $row->getHeaders(), true)['webhook']['event_id'] ?? null) === ($params['eventId'] ?? '')) {
                    return $id;
                }
            }

            return false;
        });
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            $this->updates[] = $params;

            return 1;
        });

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('flush')->willReturnCallback(function (): void {
            if ($this->flushFails) {
                throw new \RuntimeException('not allowed');
            }
        });
        $manager->method('isOpen')->willReturn(true);
        $manager->method('getConnection')->willReturn($connection);
        $manager->method('getRepository')->willReturn($repository);
        $manager->method('persist')->willReturnCallback(function (Integration $row): void {
            if ($row->getId() === null) {
                $id = count($this->rows) + 1;
                (new \ReflectionProperty(Integration::class, 'id'))->setValue($row, $id);
                $this->rows[$id] = $row;
                $this->log[] = "queued $id";
            }
        });

        $statuses = $this->createStub(StatusService::class);
        $statuses->method('discoveryStatus')->willReturnCallback(fn (string $real, string $name): Status => $this->rowStatus($real, $name));

        $lock = $this->createStub(SharedLockInterface::class);
        $locks = $this->createStub(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (SendIntegrationMessage $message, array $stamps = []): Envelope {
            if ($stamps === []) {
                $this->messages[] = $message->integrationId;
            } elseif ($stamps[0]->getDelay() >= 180_000) {
                $this->delayed[] = [$stamps[0]->getDelay(), $message->isLastResume()];
            }

            return new Envelope($message, $stamps);
        });

        $handler = new class(function (Integration $row): void {
            $this->log[] = 'executed ' . $row->getId();
            ($this->handler)($row);
        }) {
            public function __construct(private \Closure $run)
            {
            }

            public function integrate(Integration $integration): void
            {
                ($this->run)($integration);
            }
        };
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturn($handler);

        return new IntegrationService($manager, $this->createStub(ManagerRegistry::class), $this->createStub(TokenStorageInterface::class), $statuses, $locks, $container, $bus);
    }
}
