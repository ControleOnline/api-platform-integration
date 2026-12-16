<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreStockService as S;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MercadoLivreStockServiceTest extends TestCase
{
    public function testWarehouseByLogisticType(): void
    {
        self::assertSame('fulfillment', S::warehouseKind('fulfillment'));
        foreach (['self_service', 'xd_drop_off', 'cross_docking', 'drop_off', '', null] as $type) {
            self::assertSame('own', S::warehouseKind($type));
        }
    }

    #[DataProvider('moves')]
    public function testDecideMove(string $status, int $inventory, int $out, bool $restored, ?string $expected): void
    {
        self::assertSame($expected, S::decideMove($status, $inventory, $out, $restored));
    }

    public static function moves(): iterable
    {
        yield 'paid sale takes out' => ['open', 18, 0, false, 'out'];
        yield 'delivered sale takes out' => ['closed', 18, 0, false, 'out'];
        yield 'already taken out' => ['open', 18, 18, false, null];
        yield 'waiting payment does not move' => ['pending', 18, 0, false, null];
        yield 'cancelled before taking out does not move' => ['canceled', 18, 0, false, null];
        yield 'cancelled after taking out restores' => ['canceled', 19, 18, false, 'restore'];
        yield 'restores only once' => ['canceled', 18, 18, true, null];
        yield 'no warehouse linked' => ['open', 0, 0, false, null];
    }

    public function testJobTypesBelongToTheirIntegration(): void
    {
        self::assertSame('mercadolivre', MarketplaceJobService::providerOf('ml_stock_load'));
        self::assertSame('mercadolivre', MarketplaceJobService::providerOf('ml_stock_preview'));
        self::assertSame('ifood', MarketplaceJobService::providerOf('ifood_menu_sync'));
        self::assertNull(MarketplaceJobService::providerOf('product'));
        foreach (MarketplaceJobService::TYPES as $types) {
            foreach ($types as $type) {
                self::assertLessThanOrEqual(20, strlen($type), 'Import::importType is varchar(20) in the entity');
            }
        }
    }

    public function testLocationQuantitiesSplitFullAndOwnWarehouse(): void
    {
        self::assertSame(['own' => 7, 'fulfillment' => 5], S::locationQuantities(['locations' => [
            ['type' => 'meli_facility', 'quantity' => 5],
            ['type' => 'seller_warehouse', 'store_id' => '1', 'quantity' => 4],
            ['type' => 'seller_warehouse', 'store_id' => '2', 'quantity' => 3],
        ]]));
        self::assertSame(['own' => 9, 'fulfillment' => 0], S::locationQuantities(['locations' => [['type' => 'selling_address', 'quantity' => 9]]]));
        self::assertSame(['own' => 0, 'fulfillment' => 0], S::locationQuantities(['locations' => [['type' => 'meli_facility', 'quantity' => -2]]]));
        self::assertNull(S::locationQuantities(['message' => 'not_found']));
        self::assertNull(S::locationQuantities(null));
    }

    public function testUserProductIdsComeFromVariationsFirst(): void
    {
        self::assertSame(['MLBU1'], S::userProductIds(['user_product_id' => 'MLBU1']));
        self::assertSame(['MLBU2', 'MLBU3'], S::userProductIds([
            'user_product_id' => 'MLBU1',
            'variations' => [['user_product_id' => 'MLBU2'], ['user_product_id' => 'MLBU3'], ['user_product_id' => 'MLBU2']],
        ]));
        self::assertSame([], S::userProductIds(['id' => 'MLB1']));
    }
}
