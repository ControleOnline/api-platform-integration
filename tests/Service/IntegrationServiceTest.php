<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\RealtimeFirebase\RealtimeChannel;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebasePublisher;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\IntegrationPureHelpers;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\RealtimeBatch;
use ControleOnline\Service\StatusService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class IntegrationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        RealtimeChannel::override(true);
    }

    protected function tearDown(): void
    {
        RealtimeChannel::override(null);
    }

    public function testFirebaseOnlyRealtimeEventsAreNotPersistedNorQueued(): void
    {
        RealtimeChannel::override(false);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->method('isOpen')->willReturn(true);
        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $device = $this->createStub(Device::class);
        $other = $this->createStub(Device::class);
        $publisher = $this->createMock(RealtimeFirebasePublisher::class);
        $publisher->expects(self::exactly(2))->method('publish');

        $client = new WebsocketClient($this->buildService($entityManager, $statusService, $bus, $publisher));
        $single = $client->push($device, '{"a":1}');
        $many = $client->pushMany([$device, $other], '{"a":2}');

        self::assertNull($single->getId());
        self::assertSame('Websocket', $single->getQueueName());
        self::assertCount(2, $many);
        self::assertSame($other, $many[1]->getDevice());
        self::assertSame('{"a":2}', $many[1]->getBody());
    }

    public function testFirebaseOnlyKeepsOtherQueuesPersisted(): void
    {
        RealtimeChannel::override(false);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));
        $entityManager->method('isOpen')->willReturn(true);
        $persisted = 0;
        $entityManager->method('persist')->willReturnCallback(function (Integration $row) use (&$persisted): void {
            $this->setEntityId($row, ++$persisted);
        });
        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message) => new Envelope($message));

        $service = $this->buildService($entityManager, $statusService, $bus);
        $service->addIntegration('{"a":1}', 'PushNotification', $this->createStub(Device::class));

        self::assertSame(1, $persisted);
    }
    public function testAddManagerPushIntegrationsQueuesOnlyManagerDevicesWithToken(): void
    {
        $company = $this->createStub(People::class);
        $targetDevice = new Device();
        $targetDevice->setDevice('android-manager');
        $targetDevice->setMetadata([
            'pushTokens' => [
                'manager' => [
                    'android' => [
                        'deviceToken' => 'fcm-token-1',
                    ],
                ],
            ],
        ]);

        $duplicateTokenDevice = new Device();
        $duplicateTokenDevice->setDevice('android-manager-duplicate');
        $duplicateTokenDevice->setMetadata([
            'pushTokens' => [
                'manager' => [
                    'android' => [
                        'deviceToken' => 'fcm-token-1',
                    ],
                ],
            ],
        ]);

        $deviceWithoutToken = new Device();
        $deviceWithoutToken->setDevice('android-manager-no-token');

        $pdvDevice = new Device();
        $pdvDevice->setDevice('pdv');
        $pdvDevice->setMetadata([
            'pushTokens' => [
                'manager' => [
                    'android' => [
                        'deviceToken' => 'fcm-token-pdv',
                    ],
                ],
            ],
        ]);

        $targetConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($targetDevice)
            ->setType('MANAGER');
        $duplicateConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($duplicateTokenDevice)
            ->setType('MANAGER');
        $noTokenConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($deviceWithoutToken)
            ->setType('MANAGER');
        $pdvConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($pdvDevice)
            ->setType('PDV');

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository
            ->expects(self::once())
            ->method('findBy')
            ->with(['people' => $company])
            ->willReturn([$targetConfig, $duplicateConfig, $noTokenConfig, $pdvConfig]);

        $openStatus = $this->createStub(Status::class);
        $statusService = $this->createMock(StatusService::class);
        $statusService
            ->expects(self::once())
            ->method('discoveryStatus')
            ->with('open', 'open', 'integration')
            ->willReturn($openStatus);

        $persistedIntegrations = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager
            ->expects(self::once())
            ->method('getRepository')
            ->with(DeviceConfig::class)
            ->willReturn($repository);
        $entityManager
            ->expects(self::once())
            ->method('persist')
            ->willReturnCallback(function (Integration $integration) use (&$persistedIntegrations): void {
                $this->setEntityId($integration, 555);
                $persistedIntegrations[] = $integration;
            });
        $entityManager
            ->expects(self::once())
            ->method('flush');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static fn(object $message, array $stamps = []): Envelope => new Envelope($message, $stamps));

        $service = $this->buildService($entityManager, $statusService, $bus);

        $count = $service->addManagerPushIntegrations('{"event":"order.created"}', $company);

        self::assertSame(1, $count);
        self::assertCount(1, $persistedIntegrations);
        self::assertSame('PushNotification', $persistedIntegrations[0]->getQueueName());
        self::assertSame($targetDevice, $persistedIntegrations[0]->getDevice());
        self::assertSame($company, $persistedIntegrations[0]->getPeople());
    }

    /** A Mercado Livre sale reaches the web app of the company MANAGER device (no Android app token). */
    public function testMercadoLivreOrderQueuesPushForWebManagerDevice(): void
    {
        [$count, $persisted] = $this->queueOrderPush('{"event":"order.created","orderId":"901"}', 'web');

        self::assertSame(1, $count);
        self::assertSame('PushNotification', $persisted[0]->getQueueName());
    }

    /** iFood/99Food and every other channel share the same path: a second dispatch of the order adds nothing. */
    public function testOrderAlreadyPushedToTheDeviceIsNotQueuedAgain(): void
    {
        [$count, $persisted] = $this->queueOrderPush('{"event":"order.created","orderId":"902"}', 'android', null, [31]);

        self::assertSame(0, $count);
        self::assertSame([], $persisted);
    }

    public function testCompanyWithNewOrderPushOffQueuesNothing(): void
    {
        [$count, $persisted] = $this->queueOrderPush('{"event":"order.created","orderId":"903"}', 'android', '0');

        self::assertSame(0, $count);
        self::assertSame([], $persisted);
    }

    /** @return array{0: int, 1: list<Integration>} */
    private function queueOrderPush(string $message, string $platform, ?string $config = null, array $pushedDevices = []): array
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $device = new Device();
        $device->setDevice('manager');
        $device->setMetadata(['pushTokens' => ['manager' => [$platform => ['deviceToken' => 'fcm-token-1']]]]);
        (new \ReflectionProperty(Device::class, 'id'))->setValue($device, 31);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([
            (new DeviceConfig())->setPeople($company)->setDevice($device)->setType('MANAGER'),
        ]);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($config ?? false);
        $connection->method('fetchFirstColumn')->willReturn($pushedDevices);
        $persisted = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('persist')->willReturnCallback(function (Integration $integration) use (&$persisted): void {
            $this->setEntityId($integration, 600);
            $persisted[] = $integration;
        });
        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $m, array $stamps = []): Envelope => new Envelope($m, $stamps));

        $count = $this->buildService($entityManager, $statusService, $bus)->addManagerPushIntegrations($message, $company);

        return [$count, $persisted];
    }

    public function testAddManagerPushIntegrationsRollsBackWhenMessengerDispatchFails(): void
    {
        $company = $this->createStub(People::class);
        $targetDevice = new Device();
        $targetDevice->setDevice('android-manager');
        $targetDevice->setMetadata([
            'pushTokens' => [
                'manager' => [
                    'android' => [
                        'deviceToken' => 'fcm-token-1',
                    ],
                ],
            ],
        ]);

        $targetConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($targetDevice)
            ->setType('MANAGER');

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository
            ->expects(self::once())
            ->method('findBy')
            ->with(['people' => $company])
            ->willReturn([$targetConfig]);

        $openStatus = $this->createStub(Status::class);
        $statusService = $this->createMock(StatusService::class);
        $statusService
            ->expects(self::once())
            ->method('discoveryStatus')
            ->with('open', 'open', 'integration')
            ->willReturn($openStatus);

        $persistedIntegrations = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::once())->method('rollBack');
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager
            ->expects(self::once())
            ->method('getRepository')
            ->with(DeviceConfig::class)
            ->willReturn($repository);
        $entityManager
            ->expects(self::once())
            ->method('persist')
            ->willReturnCallback(function (Integration $integration) use (&$persistedIntegrations): void {
                $this->setEntityId($integration, 556);
                $persistedIntegrations[] = $integration;
            });
        $entityManager
            ->expects(self::once())
            ->method('flush');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new \RuntimeException('messenger transport unavailable'));

        $service = $this->buildService($entityManager, $statusService, $bus);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('messenger transport unavailable');

        $service->addManagerPushIntegrations('{"event":"order.created"}', $company);
    }

    public function testExecuteIntegrationRetriesIfoodWebhookFailuresBeforeMarkingError(): void
    {
        $integration = new Integration();
        $integration->setQueueName('iFood');
        $integration->setBody('{"orderId":"6557f98b-1926-41bc-99a6-7f2d49d1fe3d"}');
        $this->setEntityId($integration, 77);

        $reloadedIntegration = new Integration();
        $reloadedIntegration->setQueueName('iFood');
        $reloadedIntegration->setBody('{"orderId":"6557f98b-1926-41bc-99a6-7f2d49d1fe3d"}');
        $this->setEntityId($reloadedIntegration, 77);

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['find'])
            ->getMock();

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with('SELECT GET_LOCK(:lockKey, 0)', ['lockKey' => 'integration:execute:77'])
            ->willReturn(1);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with('SELECT RELEASE_LOCK(:lockKey)', ['lockKey' => 'integration:execute:77']);

        $freshManager = $this->createMock(EntityManagerInterface::class);
        $freshManager->method('isOpen')->willReturn(true);
        $freshManager->method('getConnection')->willReturn($connection);
        $freshManager->expects(self::exactly(2))
            ->method('getRepository')
            ->with(Integration::class)
            ->willReturn($repository);
        $freshManager->expects(self::exactly(2))
            ->method('persist')
            ->with($reloadedIntegration);
        $freshManager->expects(self::exactly(2))
            ->method('flush');

        $repository
            ->expects(self::exactly(2))
            ->method('find')
            ->with(77)
            ->willReturn($reloadedIntegration);

        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::once())->method('resetManager');
        $managerRegistry->expects(self::once())
            ->method('getManagerForClass')
            ->with(Integration::class)
            ->willReturn($freshManager);

        $closedManager = $this->createMock(EntityManagerInterface::class);
        $closedManager->expects(self::once())
            ->method('isOpen')
            ->willReturn(false);
        $closedManager->expects(self::never())->method('getRepository');
        $closedManager->expects(self::never())->method('persist');
        $closedManager->expects(self::never())->method('flush');

        $openStatus = $this->createStub(Status::class);
        $openStatus->method('getStatus')->willReturn('open');
        $openStatus->method('getRealStatus')->willReturn('open');
        $reloadedIntegration->setStatus($openStatus);

        $processingStatus = $this->createStub(Status::class);
        $processingStatus->method('getStatus')->willReturn('pending');
        $processingStatus->method('getRealStatus')->willReturn('processing');

        $statusService = $this->createMock(StatusService::class);
        $statusService->expects(self::exactly(2))
            ->method('discoveryStatus')
            ->willReturnCallback(static function (string $statusName, string $realStatus, string $context) use ($processingStatus, $openStatus): Status {
                if ($statusName === 'pending' && $realStatus === 'processing' && $context === 'integration') {
                    return $processingStatus;
                }

                if ($statusName === 'open' && $realStatus === 'open' && $context === 'integration') {
                    return $openStatus;
                }

                throw new \RuntimeException('Unexpected status discovery call.');
            });

        $lock = $this->createStub(SharedLockInterface::class);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects(self::once())
            ->method('createLock')
            ->with('integration:start')
            ->willReturn($lock);

        $containerService = new class() {
            public function integrate(Integration $integration)
            {
                throw new \RuntimeException('downstream failure');
            }
        };

        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::once())
            ->method('has')
            ->with('ControleOnline\\Service\\iFoodService')
            ->willReturn(true);
        $container->expects(self::once())
            ->method('get')
            ->with('ControleOnline\\Service\\iFoodService')
            ->willReturn($containerService);

        $bus = $this->createMock(MessageBusInterface::class);
        $dispatchedMessage = null;
        $dispatchedStamps = [];
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $message, array $stamps = []) use (&$dispatchedMessage, &$dispatchedStamps): Envelope {
                $dispatchedMessage = $message;
                $dispatchedStamps = $stamps;

                return new Envelope($message, $stamps);
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(
                'Integration queue execution failed',
                self::callback(static function (array $context) use ($reloadedIntegration): bool {
                    return $context['logEntity'] === $reloadedIntegration
                        && $context['integrationId'] === 77
                        && $context['queueName'] === 'iFood'
                        && $context['retry'] === 1
                        && $context['class'] === \RuntimeException::class
                        && $context['message'] === 'downstream failure'
                        && $context['bodyPreview'] === '{"orderId":"6557f98b-1926-41bc-99a6-7f2d49d1fe3d"}';
                })
            );

        $loggerService = $this->createMock(LoggerService::class);
        $loggerService->expects(self::exactly(2))
            ->method('getLogger')
            ->with('integration')
            ->willReturn($logger);

        $security = $this->createStub(TokenStorageInterface::class);

        $service = new IntegrationService(
            $closedManager,
            $managerRegistry,
            $security,
            $statusService,
            $lockFactory,
            $container,
            $bus,
            $loggerService
        );

        $service->executeIntegration($integration);

        self::assertSame(1, $reloadedIntegration->getRetry());
        self::assertSame('open', $reloadedIntegration->getStatus()->getStatus());
        self::assertSame('open', $reloadedIntegration->getStatus()->getRealStatus());
        self::assertInstanceOf(\ControleOnline\Message\SendIntegrationMessage::class, $dispatchedMessage);
        self::assertSame(77, $dispatchedMessage->integrationId);
        self::assertNotEmpty($dispatchedStamps);
        self::assertTrue(
            $dispatchedStamps[0] instanceof DelayStamp
                && $dispatchedStamps[0]->getDelay() === 60000
        );
    }

    public function testIfoodMarketplaceFinancialGenerationTriggersOnlyForConclusionEvents(): void
    {
        $service = $this->buildService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(StatusService::class)
        );

        $integration = new Integration();
        $integration->setQueueName('iFood');
        $integration->setBody('{"orderId":"ifood-order-1","type":"CONCLUDED"}');

        $order = $this->createConfiguredMock(Order::class, [
            'getApp' => Order::APP_IFOOD,
        ]);

        self::assertTrue(
            $this->invokePrivateMethod(
                $service,
                'shouldGenerateMarketplaceFinancial',
                $integration,
                $order,
            )
        );

        $integration->setBody('{"orderId":"ifood-order-1","type":"PLACED"}');

        self::assertFalse(
            $this->invokePrivateMethod(
                $service,
                'shouldGenerateMarketplaceFinancial',
                $integration,
                $order,
            )
        );
    }

    /** #131: McpChat runs left in processing by a dead process go back to open, counting a retry. */
    public function testReopenStaleProcessingReopensOnlyTheGivenQueuesWithRetriesLeft(): void
    {
        $processing = $this->createStub(Status::class);
        $processing->method('getId')->willReturn(7);
        $open = $this->createStub(Status::class);
        $open->method('getId')->willReturn(1);
        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturnCallback(
            static fn (string $status, string $real) => $real === 'processing' ? $processing : $open
        );

        $captured = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params) use (&$captured): int {
                $captured = [$sql, $params];

                return 2;
            }
        );
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('isOpen')->willReturn(true);

        $reopened = $this->buildService($entityManager, $statusService)->reopenStaleProcessing(['McpChat'], 900);

        self::assertSame(2, $reopened);
        self::assertStringContainsString('retry = retry + 1', $captured[0]);
        self::assertStringContainsString('INTERVAL 900 SECOND', $captured[0]);
        self::assertSame([1, 7, 'McpChat', 3], $captured[1]);
    }

    public function testOrderWebsocketEventsInsideARealtimeBatchAreQueuedOnceGrouped(): void
    {
        RealtimeBatch::reset();
        $device = new Device();
        $device->setDevice('pdv');
        $otherDevice = new Device();
        $otherDevice->setDevice('display');

        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));

        $persisted = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));
        $entityManager->method('persist')->willReturnCallback(function (Integration $integration) use (&$persisted): void {
            $this->setEntityId($integration, 100 + count($persisted));
            $persisted[] = $integration;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message, array $stamps = []): Envelope => new Envelope($message, $stamps));

        $service = $this->buildService($entityManager, $statusService, $bus);
        $event = static fn (string $name, int $order): string => json_encode([[
            'store' => 'orders', 'event' => $name, 'company' => 1, 'order' => $order, 'realStatus' => 'open',
        ]]);

        RealtimeBatch::run(function () use ($service, $device, $otherDevice, $event, &$persisted): void {
            $service->addIntegration($event('order.created', 1), 'Websocket', $device);
            $service->addIntegration($event('order.updated', 1), 'Websocket', $device);
            $service->addDeviceIntegrations($event('order.updated', 2), 'Websocket', [$device, $otherDevice]);
            // Not an order refresh event: queued at once.
            $service->addIntegration('{"action":"print"}', 'Websocket', $device);
            self::assertCount(1, $persisted);
        });

        self::assertCount(3, $persisted);
        $grouped = json_decode($persisted[1]->getBody(), true);
        self::assertSame($device, $persisted[1]->getDevice());
        self::assertSame(RealtimeBatch::BATCH_EVENT, $grouped[0]['event']);
        self::assertSame(3, $grouped[0]['count']);
        $single = json_decode($persisted[2]->getBody(), true);
        self::assertSame($otherDevice, $persisted[2]->getDevice());
        self::assertSame('order.updated', $single[0]['event']);
        RealtimeBatch::reset();
    }

    public function testManagerPushInsideABatchIsSentOnceAsASummary(): void
    {
        RealtimeBatch::reset();
        [$service, $company, $persisted] = $this->managerPushFixture();

        RealtimeBatch::run(function () use ($service, $company, $persisted): void {
            self::assertSame(0, $service->addManagerPushIntegrations('{"event":"order.created","company":"7","orderId":"1"}', $company));
            self::assertSame(0, $service->addManagerPushIntegrations('{"event":"order.created","company":"7","orderId":"2"}', $company));
            self::assertCount(0, $persisted);
        });

        self::assertCount(1, $persisted);
        $payload = json_decode($persisted[0]->getBody(), true);
        self::assertSame('PushNotification', $persisted[0]->getQueueName());
        self::assertSame(IntegrationPureHelpers::ORDERS_BATCH_CREATED_EVENT, $payload['event']);
        self::assertSame(2, $payload['count']);
        self::assertSame('2 pedidos novos', $payload['notificationHeader']);
        RealtimeBatch::reset();
    }

    public function testManagerPushOfAHistoricalBatchIsDropped(): void
    {
        RealtimeBatch::reset();
        [$service, $company, $persisted] = $this->managerPushFixture();

        RealtimeBatch::run(function () use ($service, $company): void {
            RealtimeBatch::markHistorical();
            $service->addManagerPushIntegrations('{"event":"order.created","company":"7","orderId":"1"}', $company);
        });

        self::assertCount(0, $persisted);
        RealtimeBatch::reset();
    }

    public function testBatchedOrderCreatedPushKeepsASingleOrderUnchanged(): void
    {
        $single = '{"event":"order.created","orderId":"9"}';
        self::assertSame($single, IntegrationPureHelpers::batchedOrderCreatedPush([$single, $single]));
    }

    /** @return array{0: IntegrationService, 1: People, 2: \ArrayObject} */
    private function managerPushFixture(): array
    {
        $company = $this->createStub(People::class);
        $device = new Device();
        $device->setDevice('android-manager');
        $device->setMetadata(['pushTokens' => ['manager' => ['android' => ['deviceToken' => 'fcm-token-1']]]]);
        $config = (new DeviceConfig())->setPeople($company)->setDevice($device)->setType('MANAGER');

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->method('findBy')->willReturn([$config]);

        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));

        $persisted = new \ArrayObject();
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('persist')->willReturnCallback(function (Integration $integration) use ($persisted): void {
            $this->setEntityId($integration, 700 + count($persisted));
            $persisted->append($integration);
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message, array $stamps = []): Envelope => new Envelope($message, $stamps));

        return [$this->buildService($entityManager, $statusService, $bus), $company, $persisted];
    }

    public function testWebsocketIntegrationsAreAlsoHandedToTheRealtimeFirebasePublisher(): void
    {
        $connection = $this->createStub(Connection::class);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('persist')->willReturnCallback(fn (Integration $row) => $this->setEntityId($row, 1));
        $statusService = $this->createStub(StatusService::class);
        $statusService->method('discoveryStatus')->willReturn($this->createStub(Status::class));
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message) => new Envelope($message));
        $device = $this->createStub(Device::class);
        $publisher = $this->createMock(RealtimeFirebasePublisher::class);
        $publisher->expects(self::exactly(2))->method('publish')->with('{"a":1}', 'Websocket', [$device]);

        $service = $this->buildService($entityManager, $statusService, $bus, $publisher);
        $service->addIntegration('{"a":1}', 'Websocket', $device);
        $service->addDeviceIntegrations('{"a":1}', 'Websocket', [$device]);
    }

    private function buildService(
        EntityManagerInterface $entityManager,
        StatusService $statusService,
        ?MessageBusInterface $bus = null,
        ?RealtimeFirebasePublisher $publisher = null
    ): IntegrationService {
        $lock = $this->createStub(SharedLockInterface::class);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory
            ->method('createLock')
            ->with('integration:start')
            ->willReturn($lock);

        return new IntegrationService(
            $entityManager,
            $this->createStub(ManagerRegistry::class),
            $this->createStub(TokenStorageInterface::class),
            $statusService,
            $lockFactory,
            $this->createStub(ContainerInterface::class),
            $bus ?? $this->createMock(MessageBusInterface::class),
            realtimeFirebase: $publisher
        );
    }

    private function invokePrivateMethod(object $object, string $methodName, mixed ...$arguments): mixed
    {
        $method = new \ReflectionMethod($object, $methodName);
        $method->setAccessible(true);

        return $method->invoke($object, ...$arguments);
    }

    private function setEntityId(object $entity, int $id): void
    {
        $property = new \ReflectionProperty(Integration::class, 'id');
        $property->setAccessible(true);
        $property->setValue($entity, $id);
    }
}
