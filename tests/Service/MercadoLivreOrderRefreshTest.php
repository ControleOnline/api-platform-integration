<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** api-platform-integration#220: the reconciliation writes an ML order only when something relevant changed. */
final class MercadoLivreOrderRefreshTest extends TestCase
{
    private const PAYLOAD = [
        'id' => '2000001',
        'status' => 'paid',
        'tags' => ['paid'],
        'pack_id' => null,
        'date_created' => '2026-12-15T10:00:00.000-03:00',
        'total_amount' => 99.9,
    ];

    public function testUnchangedOrderOnlyTouchesTheSyncTimestampWithPlainSql(): void
    {
        $status = new Status();
        $order = $this->order($status, 99.9);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::callback(static fn (string $sql): bool => str_contains($sql, 'alter_date = alter_date')
                    && str_contains($sql, '$.MercadoLivre.last_synced_at')),
                self::callback(static fn (array $params): bool => $params['id'] === 501)
            );

        $entityManager = $this->entityManager($status, $connection);
        $entityManager->expects(self::never())->method('flush');
        $alterDate = $order->getAlterDate();

        $result = $this->service($entityManager, $order)->importOrderPayload(self::PAYLOAD, $this->createStub(People::class));

        self::assertSame($order, $result);
        self::assertSame($alterDate, $order->getAlterDate());
    }

    public function testChangedTotalIsWrittenThroughTheEntityOnce(): void
    {
        $status = new Status();
        $order = $this->order($status, 50.0);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        $entityManager = $this->entityManager($status, $connection);
        $entityManager->expects(self::once())->method('flush');

        $this->service($entityManager, $order)->importOrderPayload(self::PAYLOAD, $this->createStub(People::class));

        self::assertSame(99.9, (float) $order->getPrice());
        self::assertNotEquals(new \DateTime('2026-12-01 00:00:00'), $order->getAlterDate());
    }

    private function order(Status $status, float $price): Order
    {
        $order = new Order();
        $id = new \ReflectionProperty(Order::class, 'id');
        $id->setAccessible(true);
        $id->setValue($order, 501);
        $items = new \ReflectionProperty(Order::class, 'orderProducts');
        $items->setAccessible(true);
        $items->setValue($order, new ArrayCollection([new \stdClass()]));

        $order->setStatus($status);
        $order->setPrice($price);
        $order->setComments('Mercado Livre #2000001');
        $order->setAlterDate(new \DateTime('2026-12-01 00:00:00'));
        $order->addOtherInformations('MercadoLivre', MercadoLivreService::orderRemoteState(self::PAYLOAD, '2000001', ['paid']) + [
            'last_synced_at' => '2026-12-01 00:00:00',
        ]);

        return $order;
    }

    private function entityManager(Status $status, Connection $connection): EntityManagerInterface
    {
        $statusRepository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getMock();
        $statusRepository->method('findOneBy')->willReturn($status);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($statusRepository);
        $entityManager->method('getConnection')->willReturn($connection);

        return $entityManager;
    }

    private function service(EntityManagerInterface $entityManager, Order $order): MercadoLivreService
    {
        $extraData = $this->createStub(ExtraDataService::class);
        $extraData->method('getEntityByExtraData')->willReturn($order);
        $loggerService = $this->createStub(LoggerService::class);
        $loggerService->method('getLogger')->willReturn(new NullLogger());

        return new MercadoLivreService(
            $entityManager,
            $this->createStub(MercadoLivreClient::class),
            $this->createStub(ConfigService::class),
            $extraData,
            $this->createStub(FileService::class),
            $this->createStub(PeopleService::class),
            $this->createStub(PeopleRoleService::class),
            $this->createStub(StatusService::class),
            $loggerService,
        );
    }
}
