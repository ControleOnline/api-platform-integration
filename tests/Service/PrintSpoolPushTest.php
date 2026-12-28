<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Integration;
use ControleOnline\Service\FirebaseCloudMessagingService;
use ControleOnline\Service\IntegrationPureHelpers;
use ControleOnline\Service\ManagerOrderPushService;
use ControleOnline\Service\PushNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

if (!class_exists(Device::class)) {
    require_once __DIR__ . '/../Support/DeviceStub.php';
}

/** Print wake-up by Firebase (api-platform-integration#586). */
class PrintSpoolPushTest extends TestCase
{
    private function device(array $pushTokens): Device
    {
        $device = new Device();
        $device->setDevice('tablet-1');
        $device->setMetadata(['pushTokens' => $pushTokens]);

        return $device;
    }

    public function testPrintSlotComesFirstAndTokensAreNotRepeated(): void
    {
        $device = $this->device([
            'manager' => ['android' => ['deviceToken' => 'token-manager']],
            'print' => ['android' => ['deviceToken' => 'token-print']],
            'ppc' => ['android' => ['deviceToken' => 'token-print'], 'web' => ['deviceToken' => 'token-web']],
        ]);

        self::assertSame(['token-print', 'token-manager'], IntegrationPureHelpers::extractPrintAndroidPushTokens($device));
    }

    public function testDeviceWithoutTokensGivesNoTokens(): void
    {
        self::assertSame([], IntegrationPureHelpers::extractPrintAndroidPushTokens($this->device([])));
    }

    public function testPrintSpoolSendsDataOnlyMessageWithoutJobContent(): void
    {
        $integration = $this->createStub(Integration::class);
        $integration->method('getBody')->willReturn(json_encode(['event' => 'print.spool', 'spoolId' => 42, 'device' => 'tablet-1']));
        $integration->method('getDevice')->willReturn($this->device(['print' => ['android' => ['deviceToken' => 'token-print']]]));

        $fcm = $this->createMock(FirebaseCloudMessagingService::class);
        $fcm->expects(self::once())->method('sendDataToToken')
            ->with('token-print', ['type' => 'print-spool', 'spoolId' => '42', 'device' => 'tablet-1', 'stage' => 'ready'])
            ->willReturn([]);

        $service = new PushNotificationService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ManagerOrderPushService::class),
            $this->createStub(LoggerInterface::class),
            $fcm,
        );
        $service->integrate($integration);
    }

    public function testPrintSpoolWithoutTokenIsSkippedWithoutError(): void
    {
        $integration = $this->createStub(Integration::class);
        $integration->method('getBody')->willReturn(json_encode(['event' => 'print.spool', 'spoolId' => 42]));
        $integration->method('getDevice')->willReturn($this->device([]));

        $fcm = $this->createMock(FirebaseCloudMessagingService::class);
        $fcm->expects(self::never())->method('sendDataToToken');

        $service = new PushNotificationService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ManagerOrderPushService::class),
            $this->createStub(LoggerInterface::class),
            $fcm,
        );
        $service->integrate($integration);
        self::assertTrue(true);
    }

    public function testPrintRequestWakesTheDeviceToStandBy(): void
    {
        $integration = $this->createStub(Integration::class);
        $integration->method('getBody')->willReturn(json_encode(['event' => 'print.request', 'spoolId' => 43, 'device' => 'tablet-1']));
        $integration->method('getDevice')->willReturn($this->device(['print' => ['android' => ['deviceToken' => 'token-print']]]));

        $fcm = $this->createMock(FirebaseCloudMessagingService::class);
        $fcm->expects(self::once())->method('sendDataToToken')
            ->with('token-print', ['type' => 'print-spool', 'spoolId' => '43', 'device' => 'tablet-1', 'stage' => 'request'])
            ->willReturn([]);

        $service = new PushNotificationService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ManagerOrderPushService::class),
            $this->createStub(LoggerInterface::class),
            $fcm,
        );
        $service->integrate($integration);
    }
}
