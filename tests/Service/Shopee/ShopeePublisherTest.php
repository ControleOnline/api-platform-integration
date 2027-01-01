<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\Shopee\ShopeeCatalogOperations;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeProductOperations;
use ControleOnline\Service\Shopee\ShopeePublisher;
use ControleOnline\Service\Shopee\ShopeeStockPolicy;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ShopeePublisherTest extends TestCase
{
    public function testExistingShopItemIsLinkedNotCreated(): void
    {
        $extra = $this->createMock(ExtraDataService::class);
        $extra->expects($this->once())->method('upsertExtraDataValue')
            ->with(ShopeeConnectionStore::APP_CONTEXT, 'Product', 10, ShopeePublisher::LINK_FIELD, '58226771120', 'text', 'shopee');
        $catalog = $this->createMock(ShopeeCatalogOperations::class);
        $catalog->expects($this->never())->method('addItem');
        $ml = $this->createMock(MercadoLivreClient::class);
        $ml->expects($this->never())->method('getItem');

        $result = $this->publisher($extra, $catalog, $ml, true, [['id' => 10, 'sku' => 'ABC', 'ml_id' => 'MLB1', 'available' => 3]])
            ->run($this->company(), false, ['limit' => 1]);

        $this->assertTrue($result['success']);
        $this->assertSame('linked_existing', $result['rows'][0]['status']);
        $this->assertSame(58226771120, $result['rows'][0]['item_id']);
    }

    public function testDryRunReportsWouldLinkAndWritesNothing(): void
    {
        $extra = $this->createMock(ExtraDataService::class);
        $extra->expects($this->never())->method('upsertExtraDataValue');
        $catalog = $this->createMock(ShopeeCatalogOperations::class);
        $catalog->expects($this->never())->method('addItem');

        $result = $this->publisher($extra, $catalog, $this->createStub(MercadoLivreClient::class), true, [['id' => 10, 'sku' => 'ABC', 'ml_id' => 'MLB1', 'available' => 3]])
            ->run($this->company(), true);

        $this->assertSame('would_link_existing', $result['rows'][0]['status']);
    }

    public function testFailedShopScanAbortsInsteadOfRiskingDuplicates(): void
    {
        $extra = $this->createMock(ExtraDataService::class);
        $extra->expects($this->never())->method('upsertExtraDataValue');
        $catalog = $this->createMock(ShopeeCatalogOperations::class);
        $catalog->expects($this->never())->method('addItem');

        $result = $this->publisher($extra, $catalog, $this->createStub(MercadoLivreClient::class), false, [['id' => 10, 'sku' => 'ABC', 'ml_id' => 'MLB1', 'available' => 3]])
            ->run($this->company(), false);

        $this->assertFalse($result['success']);
        $this->assertStringStartsWith('shop_index_failed', $result['error']);
        $this->assertSame([], $result['rows']);
    }

    public function testLinkingDoesNotConsumeThePublishLimit(): void
    {
        $extra = $this->createMock(ExtraDataService::class);
        $extra->expects($this->exactly(2))->method('upsertExtraDataValue');
        $catalog = $this->createStub(ShopeeCatalogOperations::class);
        $ml = $this->createStub(MercadoLivreClient::class);
        $ml->method('getItem')->willReturn(null);

        $result = $this->publisher($extra, $catalog, $ml, true, [
            ['id' => 10, 'sku' => 'ABC', 'ml_id' => 'MLB1', 'available' => 3],
            ['id' => 11, 'sku' => 'NEW', 'ml_id' => 'MLB2', 'available' => 2],
            ['id' => 12, 'sku' => 'ABC', 'ml_id' => 'MLB3', 'available' => 1],
        ])->run($this->company(), false, ['limit' => 1]);

        $this->assertSame(['linked_existing', 'blocked', 'linked_existing'], array_column($result['rows'], 'status'));
    }

    private function publisher(ExtraDataService $extra, ShopeeCatalogOperations $catalog, MercadoLivreClient $ml, bool $indexOk, array $candidates): ShopeePublisher
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($candidates);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $policy = $this->createStub(ShopeeStockPolicy::class);
        $policy->method('sourceInventoryId')->willReturn(1);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('isConnected')->willReturn(true);
        $products = $this->createStub(ShopeeProductOperations::class);
        $products->method('skuIndex')->willReturn($indexOk
            ? ['success' => true, 'index' => ['ABC' => [['item_id' => 58226771120, 'model_id' => 0, 'stock' => 3]]], 'scanned' => 1]
            : ['success' => false, 'error' => 'item_base_info_failed']);

        return new ShopeePublisher($em, $ml, $catalog, $policy, $store, $extra, $products);
    }

    private function company(): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(7);

        return $company;
    }
}
