<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Status;
use ControleOnline\Message\SendIntegrationMessage;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\DispatchOutcome;
use ControleOnline\Service\WebhookWorker\IntegrationRowRunner;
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
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

require_once __DIR__ . '/WebhookConsumerTest.php';

/**
 * Kim's flow (31/12/2026): the event is moved to the real database, processed there and only then deleted
 * from Firebase. The real IntegrationService runs over rows in memory.
 */
final class ProcessBeforeDeleteTest extends TestCase
{
    /** @var array<int, Integration> */
    private array $rows = [];
    /** @var list<array{0: int, 1: list<object>}> */
    private array $messages = [];
    /** @var list<string> */
    private array $log = [];
    private bool $locked = false;
    private bool $flushFails = false;
    /** @var list<int> rows closed by plain SQL */
    private array $forced = [];
    private bool $old = false;
    /** @var \Closure(Integration): void */
    private \Closure $handler;

    protected function setUp(): void
    {
        $this->handler = static function (): void {
        };
    }

    public function testTheRowIsProcessedBeforeTheEventIsDeleted(): void
    {
        $result = $this->batch($this->service());

        self::assertSame('delete', $result['action']);
        self::assertSame(['queued 1', 'processed 1', 'consolidated done'], $this->log);
        self::assertSame('closed', $this->rows[1]->getStatus()->getStatus());
    }

    public function testMessengerIsOnlyASafetyNetForTheRow(): void
    {
        $service = $this->service();
        $this->batch($service);

        [$id, $stamps] = $this->messages[0];
        self::assertSame(1, $id);
        self::assertInstanceOf(DelayStamp::class, $stamps[0]);
        self::assertSame(WebhookIntegrationScope::SAFETY_NET_DELAY_MS, $stamps[0]->getDelay());

        // The delayed message arrives: the closed row is not executed again.
        $service->executeIntegration($this->rows[1]);
        self::assertSame(1, $this->times('processed 1'));
    }

    public function testFailureKeepsTheEventAndTheNextAttemptUsesTheSameRow(): void
    {
        $failures = 1;
        $this->handler = static function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new \RuntimeException('iFood is down');
            }
        };
        $service = $this->service();
        $store = new MemConsolidation();

        $first = $this->batch($service, $store);
        self::assertSame(['retry', DispatchOutcome::PROCESSING_RETRY, 1], [$first['action'], $first['status'], $first['attempts']]);
        self::assertSame([], $store->rows);

        self::assertSame('delete', $this->batch($service, $store, ['attempts' => 1])['action']);
        self::assertCount(1, $this->rows, 'no second row for the same event');
        self::assertSame(2, $this->times('processed 1'));
    }

    public function testExhaustedRowGoesToTheDeadLettersWithTheBody(): void
    {
        $this->handler = static fn () => throw new \RuntimeException('broken');
        $service = $this->service();
        $store = new MemConsolidation();
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            self::assertSame('retry', $this->batch($service, $store, ['attempts' => $attempt])['action']);
        }

        self::assertSame('delete', $this->batch($service, $store, ['attempts' => 3])['action']);
        $dead = current($store->rows);
        self::assertSame('dead', $dead['status']);
        self::assertStringContainsString('order-1', $dead['payload']);
        self::assertSame('error', $this->rows[1]->getStatus()->getStatus());

        // webhooks:replay-dead after the fix: the same row gets a new round.
        $this->handler = static function (): void {
        };
        self::assertSame(IntegrationService::PROCESS_FAILED, $service->processNow(1));
        self::assertSame(IntegrationService::PROCESS_DONE, $service->processNow(1, true));
    }

    /** Real case of the iFood PLACED: the handler leaves the entity manager refusing every flush. */
    public function testFailureThatCannotBeRecordedEndsAsErrorAndIsNotRepeated(): void
    {
        $this->handler = function (): void {
            $this->flushFails = true;
            throw new \RuntimeException('not allowed');
        };
        $service = $this->service();
        $store = new MemConsolidation();

        self::assertSame('delete', $this->batch($service, $store)['action']);
        self::assertSame('dead', current($store->rows)['status']);
        self::assertStringContainsString('order-1', current($store->rows)['payload']);
        self::assertSame([1], $this->forced);
        self::assertSame(1, $this->times('processed 1'));
    }

    /** Real case of 30/12: the container files were being replaced when the PLACED was processed. */
    public function testDeployInProgressUsesNoAttemptOfTheEventNorOfTheRow(): void
    {
        $deploying = true;
        $this->handler = static function () use (&$deploying): void {
            if ($deploying) {
                throw new \Error("Failed opening required '/api/var/cache/prod/ContainerX/getYService.php' (include_path='.')");
            }
        };
        $service = $this->service();
        $store = new MemConsolidation();
        for ($i = 0; $i < 15; ++$i) {
            self::assertSame('keep', $this->batch($service, $store)['action']);
        }
        self::assertSame(0, $this->rows[1]->getRetry());
        self::assertSame('open', $this->rows[1]->getStatus()->getStatus());
        self::assertSame([], $store->rows);

        $deploying = false;
        self::assertSame('delete', $this->batch($service, $store)['action']);
        self::assertSame('done', current($store->rows)['status']);
        self::assertCount(1, $this->rows);
    }

    public function testRepeatedEventNeverProcessesAgain(): void
    {
        $service = $this->service();
        $this->batch($service);
        // Another delivery (new Firestore document) of the same provider event, no consolidation yet.
        self::assertSame('delete', $this->batch($service, new MemConsolidation())['action']);
        self::assertSame(1, $this->times('processed 1'));
        self::assertCount(1, $this->rows);
    }

    public function testRowRunningInMessengerKeepsTheEventUntouched(): void
    {
        $service = $this->service();
        $store = new MemConsolidation();
        $this->locked = true;
        // Messenger claimed the row between the insert and our turn.
        $result = $this->batch($service, $store, [], function (): void {
            $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));
        });
        self::assertSame('keep', $result['action']);
        self::assertSame(0, $this->times('processed 1'));

        $this->rows[1]->setStatus($this->rowStatus('closed', 'closed'));
        self::assertSame('delete', $this->batch($service, $store)['action'], 'Messenger finished it');
        self::assertSame(0, $this->times('processed 1'));
    }

    public function testRowOfADeadProcessIsTakenAgainOnlyWhenOldAndUnlocked(): void
    {
        $service = $this->service();
        $this->batch($service);
        $this->rows[1]->setStatus($this->rowStatus('pending', 'processing'));

        self::assertSame(IntegrationService::PROCESS_BUSY, $service->processNow(1), 'recent');
        $this->old = true;
        $this->locked = true;
        self::assertSame(IntegrationService::PROCESS_BUSY, $service->processNow(1), 'still running');
        $this->locked = false;
        self::assertSame(IntegrationService::PROCESS_DONE, $service->processNow(1));
        self::assertSame(1, $this->rows[1]->getRetry());
    }

    public function testHandlerThatQueuesNothingIsDeletedAtOnce(): void
    {
        $result = $this->batch($this->service(), null, [], null, false);

        self::assertSame('delete', $result['action']);
        self::assertSame(['consolidated done'], $this->log);
    }

    public function testRefusedEventIsNeverProcessed(): void
    {
        $result = $this->batch($this->service(), null, [], null, false, 401);

        self::assertSame(['retry', 401], [$result['action'], $result['status']]);
    }

    public function testBusyEventDoesNotStopTheOthers(): void
    {
        $dispatcher = new FakeDispatcher([DispatchOutcome::PROCESSING_BUSY, 202]);
        $event = static fn (string $id): array => ['provider' => 'ifood', 'id' => $id, 'method' => 'POST', 'path' => '/webhook/ifood'];
        $answer = (new BatchProcessor(new MemConsolidation()))->process([$event('a'), $event('b')], $dispatcher, static function (): void {
        });

        self::assertSame(['keep', 'delete'], array_column($answer['results'], 'action'));
    }

    public function testOutsideAWebhookTheQueueIsUnchanged(): void
    {
        $this->service()->addIntegration('{}', 'Asaas');

        self::assertSame([], $this->messages[0][1], 'Messenger runs it at once');
        self::assertNull($this->rows[1]->getHeaders());
    }

    private function times(string $entry): int
    {
        return count(array_keys($this->log, $entry, true));
    }

    /** One event through BatchProcessor -> kernel (handler that queues one row) -> rows processed. */
    private function batch(IntegrationService $service, ?MemConsolidation $store = null, array $event = [], ?\Closure $beforeRun = null, bool $queues = true, int $status = 202): array
    {
        $kernel = new class($service, $queues, $status) implements HttpKernelInterface {
            public function __construct(private IntegrationService $service, private bool $queues, private int $status)
            {
            }

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                if ($this->queues) {
                    $this->service->addIntegration($request->getContent(), 'Asaas');
                }

                return new Response('', $this->status);
            }
        };
        $runner = new class($service, $beforeRun) implements IntegrationRowRunner {
            public function __construct(private IntegrationService $service, private ?\Closure $before)
            {
            }

            public function run(Request $request, array $rows, ?string $domain): array
            {
                ($this->before)?->__invoke();
                foreach ($rows as $row) {
                    $state = $this->service->processNow($row);
                    if ($state !== IntegrationService::PROCESS_DONE) {
                        return [['retry' => DispatchOutcome::PROCESSING_RETRY, 'failed' => DispatchOutcome::PROCESSING_FAILED, 'busy' => DispatchOutcome::PROCESSING_BUSY][$state], $state];
                    }
                }

                return [200, ''];
            }
        };
        $store ??= new MemConsolidation();
        $answer = (new BatchProcessor($store))->process([$event + [
            'provider' => 'asaas', 'id' => 'event-a', 'method' => 'POST', 'path' => '/webhook/asaas/return/42', 'body' => '{"id":"order-1"}',
        ]], new KernelWebhookDispatcher($kernel, 'https://api', $runner), static function (): void {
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

        return $status;
    }

    private function service(): IntegrationService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Integration => $this->rows[$id] ?? null);

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                return $this->locked ? 0 : 1;
            }
            if (str_contains($sql, 'created_at <=')) {
                return $this->old ? 1 : false;
            }
            foreach ($this->rows as $id => $row) {
                if ((json_decode((string) $row->getHeaders(), true)['webhook']['event_id'] ?? null) === ($params['eventId'] ?? '')) {
                    return $id;
                }
            }

            return false;
        });

        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            $this->forced[] = $params[0];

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
            $this->messages[] = [$message->integrationId, $stamps];

            return new Envelope($message, $stamps);
        });

        $handler = new class(function (Integration $row): void {
            $this->log[] = 'processed ' . $row->getId();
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
