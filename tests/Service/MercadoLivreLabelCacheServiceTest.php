<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\MercadoLivre\MercadoLivreLabelCacheService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

class MercadoLivreLabelCacheServiceTest extends TestCase
{
    private object $info;

    private function shipment(string $status = 'ready_to_ship'): array
    {
        return ['id' => 'S1', 'status' => $status, 'substatus' => 'ready_to_print', 'logistic_type' => 'self_service'];
    }

    private function provider(): People
    {
        $this->info = (object) [];
        $provider = $this->createMock(People::class);
        $provider->method('getId')->willReturn(5);
        $provider->method('getOtherInformations')->willReturnCallback(fn () => $this->info);
        $provider->method('addOtherInformations')->willReturnCallback(function ($key, $value) use ($provider) {
            $this->info->$key = $value;

            return $provider;
        });

        return $provider;
    }

    private function order(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(10);

        return $order;
    }

    private function service(MercadoLivreClient $client, FileService $files, array $configs = [], ?File $stored = null): MercadoLivreLabelCacheService
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('find')->willReturn($stored);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $configService = $this->createMock(ConfigService::class);
        $configService->method('getConfig')->willReturnCallback(static fn ($people, string $key) => $configs[$key] ?? null);

        return new MercadoLivreLabelCacheService($entityManager, $client, $files, $configService);
    }

    public function testDownloadsOnceAndReadsFromTheCache(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getId')->willReturn(77);
        $file->method('getContent')->willReturn('%PDF-label');
        $client = $this->createMock(MercadoLivreClient::class);
        $client->expects(self::once())->method('getShipmentLabels')
            ->with(['S1'], 'pdf')
            ->willReturn(['content' => '%PDF-label', 'content_type' => 'application/pdf']);
        $files = $this->createMock(FileService::class);
        $files->expects(self::once())->method('addFile')
            ->with(self::anything(), '%PDF-label', MercadoLivreLabelCacheService::CONTEXT, 'ml-label-S1-order-10.pdf')
            ->willReturn($file);

        $provider = $this->provider();
        $service = $this->service($client, $files, [], $file);
        $entry = ['order' => $this->order(), 'orders' => [$this->order()], 'shipment' => $this->shipment()];

        self::assertSame(1, $service->refresh($provider, [$entry])['downloaded']);
        self::assertSame(['S1' => true], $service->cachedShipments($provider));
        self::assertSame(1, $service->refresh($provider, [$entry])['cached']);
        self::assertSame('%PDF-label', $service->document($provider, $entry, 'pdf', false)['content']);
    }

    public function testShipmentThatLeftDropsItsLabel(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getId')->willReturn(77);
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('getShipmentLabels')->willReturn(['content' => '%PDF', 'content_type' => 'application/pdf']);
        $files = $this->createMock(FileService::class);
        $files->method('addFile')->willReturn($file);
        $files->expects(self::once())->method('removeFile')->with($file);

        $provider = $this->provider();
        $service = $this->service($client, $files, [], $file);
        $service->onShipmentChanged($provider, $this->order(), $this->shipment());
        self::assertSame(['S1' => true], $service->cachedShipments($provider));

        $service->onShipmentChanged($provider, $this->order(), $this->shipment('shipped'));
        self::assertSame([], $service->cachedShipments($provider));
    }

    public function testParcelPackedTodayKeepsItsLabelAfterLeaving(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getId')->willReturn(77);
        $file->method('getContent')->willReturn('%PDF-flex');
        $client = $this->createMock(MercadoLivreClient::class);
        $client->expects(self::once())->method('getShipmentLabels')->willReturn(['content' => '%PDF-flex', 'content_type' => 'application/pdf']);
        $files = $this->createMock(FileService::class);
        $files->method('addFile')->willReturn($file);
        $files->expects(self::never())->method('removeFile');

        $provider = $this->provider();
        $service = $this->service($client, $files, [], $file);
        $service->onShipmentChanged($provider, $this->order(), $this->shipment());

        // The driver collected the Flex parcel packed today (CON-1814): the label stays and still matches.
        $left = $this->shipment('shipped') + ['packed_at' => date('Y-m-d') . ' 11:37:19'];
        $service->onShipmentChanged($provider, $this->order(), $left);
        self::assertSame(['S1' => true], $service->cachedShipments($provider));
        $entry = ['order' => $this->order(), 'orders' => [$this->order()], 'shipment' => $left];
        self::assertSame('%PDF-flex', $service->document($provider, $entry, 'pdf', false)['content']);
    }

    public function testCacheTurnedOffDownloadsNothing(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->expects(self::never())->method('getShipmentLabels');
        $files = $this->createMock(FileService::class);
        $service = $this->service($client, $files, [MercadoLivreLabelCacheService::CONFIG_ENABLED => '0']);
        $entry = ['order' => $this->order(), 'orders' => [$this->order()], 'shipment' => $this->shipment()];

        self::assertSame(0, $service->refresh($this->provider(), [$entry])['downloaded']);
        self::assertSame(15, $service->retentionDays($this->provider()));
    }
}
