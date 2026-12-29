<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\FirebaseCloudMessagingService;
use ControleOnline\Service\ManagerOrderPushService;
use ControleOnline\Service\NotificationRecipientPreferencesService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ManagerOrderPushServiceTest extends TestCase
{
    public function testSendCompanyEventNotificationAcceptsOrderCanceledEvent(): void
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(88);

        $device = new Device();
        $device->setDevice('android-manager');
        $device->setMetadata([
            'pushTokens' => [
                'manager' => [
                    'android' => [
                        'deviceToken' => 'fcm-token-1',
                    ],
                ],
            ],
        ]);

        $deviceConfig = (new DeviceConfig())
            ->setPeople($company)
            ->setDevice($device)
            ->setType('MANAGER');

        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository
            ->expects(self::once())
            ->method('findBy')
            ->with(['people' => $company, 'type' => 'MANAGER'])
            ->willReturn([$deviceConfig]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager
            ->expects(self::once())
            ->method('getRepository')
            ->with(DeviceConfig::class)
            ->willReturn($repository);

        $firebaseCloudMessagingService = $this->createMock(FirebaseCloudMessagingService::class);
        $firebaseCloudMessagingService
            ->expects(self::once())
            ->method('sendNotificationToToken')
            ->with(
                'fcm-token-1',
                'Pedido #71722 cancelado',
                'O pedido foi cancelado. Toque para ver os detalhes.',
                self::callback(static function (array $data): bool {
                    return ($data['event'] ?? null) === 'order.canceled'
                        && ($data['orderId'] ?? null) === '71722'
                        && ($data['companyId'] ?? null) === '88';
                })
            );

        $logger = $this->createStub(LoggerInterface::class);

        $service = new ManagerOrderPushService(
            $entityManager,
            $firebaseCloudMessagingService,
            $logger
        );

        self::assertSame(1, $service->sendCompanyEventNotification($company, [
            'event' => 'order.canceled',
            'orderId' => '71722',
        ]));
    }

    /** api-platform-integration#375: a phone whose person turned order push off is skipped. */
    public function testOrderEventsSkipPhonesOfPeopleWithOrderPushOff(): void
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(88);
        $configs = [];
        foreach (['token-of-7' => '7', 'token-of-8' => '8', 'token-without-person' => null] as $token => $peopleId) {
            $device = new Device();
            $device->setDevice('android-' . $token);
            $device->setMetadata(['pushTokens' => ['manager' => ['android' => array_filter(['deviceToken' => $token, 'peopleId' => $peopleId])]]]);
            $configs[] = (new DeviceConfig())->setPeople($company)->setDevice($device)->setType('MANAGER');
        }
        $repository = $this->getMockBuilder(EntityRepository::class)->disableOriginalConstructor()->onlyMethods(['findBy'])->getMock();
        $repository->method('findBy')->willReturn($configs);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        $preferences = $this->createStub(NotificationRecipientPreferencesService::class);
        $preferences->method('isEnabled')->willReturnCallback(
            static fn (int $peopleId, string $type, string $channel): bool => !($peopleId === 7 && $type === 'order' && $channel === 'push')
        );
        $sent = [];
        $fcm = $this->createStub(FirebaseCloudMessagingService::class);
        $fcm->method('sendNotificationToToken')->willReturnCallback(function (string $token) use (&$sent) {
            $sent[] = $token;

            return [];
        });
        $service = new ManagerOrderPushService($entityManager, $fcm, $this->createStub(LoggerInterface::class), $preferences);

        self::assertSame(2, $service->sendCompanyEventNotification($company, ['event' => 'order.canceled', 'orderId' => '1']));
        self::assertSame(['token-of-8', 'token-without-person'], $sent);

        // Store/cash events have no preference type: every phone still gets them.
        $sent = [];
        self::assertSame(3, $service->sendCompanyEventNotification($company, ['event' => 'store.opened']));
        self::assertSame(['token-of-7', 'token-of-8', 'token-without-person'], $sent);
    }

    public function testOrderCreatedReachesWebTokensWithTheOrderTag(): void
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getName')->willReturn('Loja');
        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn(901);
        $order->method('getProvider')->willReturn($company);
        $device = new Device();
        $device->setDevice('web-manager');
        $device->setMetadata(['pushTokens' => ['manager' => ['web' => ['deviceToken' => 'web-token', 'peopleId' => '7']]]]);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([(new DeviceConfig())->setPeople($company)->setDevice($device)->setType('MANAGER')]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $fcm = $this->createMock(FirebaseCloudMessagingService::class);
        $fcm->expects(self::once())->method('sendNotificationToToken')
            ->with('web-token', 'Novo pedido #901', self::anything(), self::anything(), [], ['tag' => 'manager-order-901'])
            ->willReturn([]);
        $service = new ManagerOrderPushService($entityManager, $fcm, $this->createStub(LoggerInterface::class));

        self::assertSame(1, $service->sendOrderCreatedNotification($order));
    }
}
