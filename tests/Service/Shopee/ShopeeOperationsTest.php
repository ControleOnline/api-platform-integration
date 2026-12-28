<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Shopee;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Service\Marketplace\MarketplaceStockBroadcaster;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeOrderImporter;
use ControleOnline\Service\Shopee\ShopeeOrderOperations;
use ControleOnline\Service\Shopee\ShopeeProductOperations;
use ControleOnline\Service\Shopee\ShopeeStockPolicy;
use ControleOnline\Service\Shopee\ShopeeStockSync;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\Shopee\ShopeeWriteAudit;
use ControleOnline\Service\ShopeeService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

final class ShopeeOperationsTest extends TestCase
{
    /** @var list<array{string, string, array}> */
    private array $calls = [];

    public function testInvalidWritesNeverReachShopee(): void
    {
        $products = new ShopeeProductOperations($this->service([]), new ShopeeWriteAudit());
        $company = $this->company(7);

        self::assertSame('invalid_stock', $products->updateStock($company, 100, 0, -1)['error']);
        self::assertSame('invalid_price', $products->updatePrice($company, 100, 0, 0.0)['error']);
        self::assertSame('invalid_item_id', $products->updateStock($company, 0, 0, 1)['error']);
        self::assertSame('nothing_to_update', $products->updateItem($company, 100, ['item_name' => '  '])['error']);
        self::assertSame([], $this->calls);
    }

    public function testStockUpdateWithFailedVariationIsReportedAsPartialFailure(): void
    {
        $service = $this->service(['/api/v2/product/update_stock' => ['success' => true, 'status' => 200, 'data' => ['response' => [
            'success_list' => [['model_id' => 1, 'stock' => 5]],
            'failure_list' => [['model_id' => 2, 'failed_reason' => 'model not found']],
        ]]]]);

        $result = (new ShopeeProductOperations($service, new ShopeeWriteAudit()))->updateStockList($this->company(7), 100, [1 => 5, 2 => 5], 'update_stock');

        self::assertFalse($result['success']);
        self::assertSame('partial_failure', $result['error']);
        self::assertSame([['model_id' => 2, 'reason' => 'model not found']], $result['failures']);
        self::assertSame(['item_id' => 100, 'stock_list' => [
            ['model_id' => 1, 'seller_stock' => [['stock' => 5]]],
            ['model_id' => 2, 'seller_stock' => [['stock' => 5]]],
        ]], $this->calls[0][2]['json']);
    }

    public function testStockSyncMatchesSkusSkipsUnchangedAndReportsUnmatched(): void
    {
        $service = $this->service([
            '/api/v2/product/get_item_list' => $this->ok(['item' => [['item_id' => 100], ['item_id' => 200]], 'has_next_page' => false]),
            '/api/v2/product/get_item_base_info' => $this->ok(['item_list' => [
                ['item_id' => 100, 'item_sku' => 'SIMPLE', 'has_model' => false, 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 3]]],
                ['item_id' => 200, 'item_sku' => '', 'has_model' => true],
            ]]),
            '/api/v2/product/get_model_list' => $this->ok(['model' => [
                ['model_id' => 21, 'model_sku' => 'VAR-P', 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 4]]],
                ['model_id' => 22, 'model_sku' => 'VAR-M', 'stock_info_v2' => ['summary_info' => ['total_available_stock' => 9]]],
            ]]),
            '/api/v2/product/update_stock' => $this->ok(['success_list' => [], 'failure_list' => []]),
        ]);
        $company = $this->company(7);
        $entityManager = $this->localCatalog(['SIMPLE' => 3, 'VAR-P' => 10, 'VAR-M' => 9, 'LOCAL-ONLY' => 1]);
        $store = $this->createMock(ShopeeConnectionStore::class);
        $store->expects(self::once())->method('storeState');
        $products = new ShopeeProductOperations($service, new ShopeeWriteAudit());

        $result = (new ShopeeStockSync($entityManager, $products, $store, new ShopeeWriteAudit(), $this->policy(['SIMPLE' => 3, 'VAR-P' => 10, 'VAR-M' => 9, 'LOCAL-ONLY' => 1]), $this->createStub(ExtraDataService::class)))->syncStock($company);

        self::assertTrue($result['success']);
        self::assertSame(1, $result['updated']);
        self::assertSame(2, $result['unchanged']);
        self::assertSame(['LOCAL-ONLY'], $result['unmatched_skus']);
        $writes = array_values(array_filter($this->calls, static fn (array $call): bool => $call[0] === 'POST'));
        self::assertCount(1, $writes);
        self::assertSame(['item_id' => 200, 'stock_list' => [['model_id' => 21, 'seller_stock' => [['stock' => 10]]]]], $writes[0][2]['json']);
    }

    public function testOrderListIsClampedToShopeeFifteenDayWindow(): void
    {
        $service = $this->service(['/api/v2/order/get_order_list' => $this->ok(['order_list' => [['order_sn' => 'A1', 'order_status' => 'READY_TO_SHIP']], 'more' => true, 'next_cursor' => 'c2'])]);

        $result = (new ShopeeOrderOperations($service, $this->createStub(ShopeeOrderImporter::class)))
            ->listOrders($this->company(7), '2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z', null, 500, 'bogus');

        $query = $this->calls[0][2]['query'];
        self::assertSame(15 * 86400, $query['time_to'] - $query['time_from']);
        self::assertSame(100, $query['page_size']);
        self::assertNull($query['order_status']);
        self::assertSame([['order_sn' => 'A1', 'status' => 'READY_TO_SHIP']], $result['orders']);
        self::assertSame('c2', $result['next_cursor']);
    }

    public function testImportCreatesNewOrdersRefreshesExistingOnesAndPushesMovedStockToOtherChannels(): void
    {
        $service = $this->service([
            '/api/v2/order/get_order_list' => $this->ok(['order_list' => [['order_sn' => 'OLD'], ['order_sn' => 'NEW']], 'more' => false]),
            '/api/v2/order/get_order_detail' => $this->ok(['order_list' => [
                ['order_sn' => 'OLD', 'order_status' => 'CANCELLED', 'item_list' => []],
                ['order_sn' => 'NEW', 'order_status' => 'READY_TO_SHIP', 'total_amount' => 59.9, 'create_time' => 1765000000,
                    'item_list' => [['item_id' => 100, 'item_sku' => 'SIMPLE', 'model_id' => 0, 'model_sku' => '', 'model_quantity_purchased' => 2, 'model_discounted_price' => 29.95]]],
            ]]),
        ]);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $service->method('store')->willReturn($store);
        $local = $this->createStub(Order::class);
        $local->method('getId')->willReturn(12);
        $importer = $this->createMock(ShopeeOrderImporter::class);
        $importer->expects(self::exactly(2))->method('sync')->willReturnCallback(
            static fn (People $c, array $order): array => $order['order_sn'] === 'NEW'
                ? ['order' => $local, 'created' => true, 'products' => [41]]
                : ['order' => $local, 'created' => false, 'products' => [42]]
        );
        $propagator = $this->createMock(MarketplaceStockBroadcaster::class);
        $propagator->expects(self::once())->method('broadcast')->with(self::anything(), [41, 42], ['shopee'])->willReturn(['mercadolivre' => ['success' => true]]);

        $result = (new ShopeeOrderOperations($service, $importer, $propagator))->importOrders($this->company(7));

        self::assertTrue($result['success']);
        self::assertSame(1, $result['imported']);
        self::assertSame(1, $result['updated']);
        self::assertSame(['mercadolivre' => ['success' => true]], $result['stock_propagated']);
        self::assertSame('OLD,NEW', $this->calls[1][2]['query']['order_sn_list']);
    }

    /** @param array<string, array> $responses path => call result */
    private function service(array $responses): ShopeeService
    {
        $service = $this->createStub(ShopeeService::class);
        $service->method('call')->willReturnCallback(function (People $company, string $method, string $path, array $options = []) use ($responses): array {
            $this->calls[] = [$method, $path, $options];

            return $responses[$path] ?? ['success' => false, 'status' => 404, 'data' => [], 'error' => 'unexpected_' . $path];
        });

        return $service;
    }

    private function ok(array $response): array
    {
        return ['success' => true, 'status' => 200, 'data' => ['error' => '', 'response' => $response]];
    }

    /** @param array<string, int> $stockBySku */
    private function localCatalog(array $stockBySku): EntityManagerInterface
    {
        $products = [];
        foreach ($stockBySku as $sku => $available) {
            $product = $this->createStub(Product::class);
            $product->method('getSku')->willReturn($sku);
            $product->method('getId')->willReturn(count($products) + 1);
            $products[] = $product;
        }
        $productRepository = $this->createStub(EntityRepository::class);
        $productRepository->method('findBy')->willReturn($products);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => $productRepository
        );

        return $entityManager;
    }

    /** @param array<string, int> $stockBySku product ids follow the order of the catalog (1-based) */
    private function policy(array $stockBySku): ShopeeStockPolicy
    {
        $quantities = array_values($stockBySku);
        $policy = $this->createStub(ShopeeStockPolicy::class);
        $policy->method('available')->willReturnCallback(static fn (People $company, int $productId): ?int => $quantities[$productId - 1] ?? null);

        return $policy;
    }

    private function company(int $id): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);

        return $company;
    }
}
