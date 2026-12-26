<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Picking\PickingRules;
use PHPUnit\Framework\TestCase;

/** Picking (separação) rules, api-platform-integration#274. */
class PickingRulesTest extends TestCase
{
    private function line(int $orderId, int $itemId, int $productId, float $quantity, float $picked = 0, string $variationId = '', string $limit = '2026-12-16T18:00:00'): array
    {
        return [
            'order_id' => $orderId, 'order_product_id' => $itemId, 'product_id' => $productId,
            'variation_id' => $variationId, 'variation' => $variationId !== '' ? 'Cor: ' . $variationId : '',
            'name' => 'Produto ' . $productId, 'sku' => 'SKU' . $productId, 'quantity' => $quantity, 'picked' => $picked,
            'handling_limit' => $limit, 'mode' => 'Flex',
        ];
    }

    public function testGroupsByProductAndVariationWithTotals(): void
    {
        $groups = PickingRules::group([
            $this->line(1, 11, 7, 2, 0, 'preto'),
            $this->line(2, 21, 7, 1, 1, 'preto'),
            $this->line(3, 31, 7, 3, 0, 'azul'),
            $this->line(4, 41, 9, 1, 1),
        ]);

        $byKey = array_column($groups, null, 'key');
        self::assertSame(3.0, $byKey['7:v:preto']['total']);
        self::assertSame(1.0, $byKey['7:v:preto']['picked']);
        self::assertSame(2.0, $byKey['7:v:preto']['remaining']);
        self::assertSame(2, $byKey['7:v:preto']['orders']);
        self::assertSame(3.0, $byKey['7:v:azul']['total']);
        self::assertTrue($byKey['9:']['complete']);
        self::assertTrue(end($groups)['complete'], 'complete groups go last');
    }

    public function testAllocateFillsEarliestDispatchFirstAndNeverPassesTheTotal(): void
    {
        $lines = [
            $this->line(1, 11, 7, 2, 0, '', '2026-12-17T12:00:00'),
            $this->line(2, 21, 7, 3, 1, '', '2026-12-16T12:00:00'),
        ];

        self::assertSame([21 => 2.0, 11 => 2.0], PickingRules::allocate($lines, 10));
        self::assertSame([21 => 2.0, 11 => 1.0], PickingRules::allocate($lines, 3));
    }

    public function testNegativeQuantityTakesBackFromTheLastFilled(): void
    {
        $lines = [
            $this->line(1, 11, 7, 2, 2, '', '2026-12-16T12:00:00'),
            $this->line(2, 21, 7, 2, 1, '', '2026-12-17T12:00:00'),
        ];

        self::assertSame([21 => -1.0, 11 => -1.0], PickingRules::allocate($lines, -2));
        self::assertSame([], PickingRules::allocate($lines, 0));
    }

    public function testCompleteGroupAcceptsNothingMore(): void
    {
        self::assertSame([], PickingRules::allocate([$this->line(1, 11, 7, 2, 2)], 1));
    }

    public function testGroupKeysRoundTrip(): void
    {
        self::assertSame('7:', PickingRules::groupKey(7));
        self::assertSame('7:v:123', PickingRules::groupKey(7, '123', 'Cor: Preto'));
        self::assertStringStartsWith('7:t:', PickingRules::groupKey(7, '', 'Cor: Preto'));
        self::assertSame(['product_id' => 7, 'variation_id' => '123'], PickingRules::parseGroupKey('7:v:123'));
    }

    public function testBarcodesMatchWithOrWithoutLeadingZeros(): void
    {
        self::assertSame('789812345678', PickingRules::normalizeBarcode(' 0789812345678 '));
        self::assertSame(PickingRules::normalizeBarcode('012345678905'), PickingRules::normalizeBarcode('0012345678905'));
        self::assertSame('MLB123', PickingRules::normalizeBarcode('mlb123'));
        self::assertTrue(PickingRules::looksLikeBarcode('7891234567895'));
        self::assertFalse(PickingRules::looksLikeBarcode('12'));
        self::assertSame(['product_id' => 15, 'variation_id' => '88'], PickingRules::parseInternalCode('p15-88'));
        self::assertNull(PickingRules::parseInternalCode('15'));
    }

    public function testReadsGtinOfTheListingAndOfEachVariation(): void
    {
        $item = [
            'attributes' => [['id' => 'BRAND', 'value_name' => 'X'], ['id' => 'GTIN', 'value_name' => '7898945080293, 07898945080309']],
            'variations' => [
                [
                    'id' => 177163823616,
                    'attribute_combinations' => [['id' => 'COLOR', 'name' => 'Cor', 'value_name' => 'Cinza']],
                    'attributes' => [['id' => 'GTIN', 'value_name' => '7898945080316']],
                ],
                ['id' => 2, 'attribute_combinations' => [], 'attributes' => [['id' => 'MAIN_COLOR', 'value_name' => 'Azul']]],
            ],
        ];

        self::assertSame([
            ['variation_id' => '', 'variation' => '', 'code' => '7898945080293'],
            ['variation_id' => '', 'variation' => '', 'code' => '7898945080309'],
            ['variation_id' => '177163823616', 'variation' => 'Cor: Cinza', 'code' => '7898945080316'],
        ], PickingRules::mercadoLivreGtins($item));
        self::assertSame([], PickingRules::mercadoLivreGtins(['attributes' => [['id' => 'GTIN', 'value_name' => 'sem código']]]));
    }

    public function testFullProductByListingLogisticType(): void
    {
        self::assertTrue(PickingRules::isFullProduct('fulfillment', null));
        self::assertTrue(PickingRules::isFullProduct('  FulFillment ', ''));
        self::assertTrue(PickingRules::isFullProduct("fulfillment\n", '   '));
    }

    public function testFullProductByInventoryId(): void
    {
        self::assertTrue(PickingRules::isFullProduct(null, 'ABCD12345'));
        self::assertTrue(PickingRules::isFullProduct('xd_drop_off', 'ABCD12345'));
        self::assertTrue(PickingRules::isFullProduct('self_service', ' ABCD12345 '));
    }

    public function testNonFullListingsStayInPicking(): void
    {
        foreach (['xd_drop_off', 'self_service', 'cross_docking', 'drop_off'] as $logisticType) {
            self::assertFalse(PickingRules::isFullProduct($logisticType, null), $logisticType);
            self::assertFalse(PickingRules::isFullProduct($logisticType, ''), $logisticType);
            self::assertFalse(PickingRules::isFullProduct($logisticType, '   '), $logisticType);
        }
    }

    /** api-platform-integration#475: an agency/Flex line is never hidden by a Full mark on the item. */
    public function testNonFullShipmentLineIgnoresFullWarehouseMark(): void
    {
        $isFull = static fn (string $type, string $name): bool => $type === 'fulfillment' || stripos($name, 'full') !== false;

        self::assertNull(PickingRules::shipmentLineInventory(['id' => 20, 'type' => 'fulfillment', 'name' => 'Full Mercado Livre'], $isFull));
        self::assertNull(PickingRules::shipmentLineInventory(['id' => 20, 'type' => 'stock', 'name' => 'Full Mercado Livre'], $isFull));
        self::assertNull(PickingRules::shipmentLineInventory(null, $isFull));
        $store = ['id' => 3, 'type' => 'stock', 'name' => 'Galpão Brás'];
        self::assertSame($store, PickingRules::shipmentLineInventory($store, $isFull));
    }

    public function testMissingDataIsNotFull(): void
    {
        self::assertFalse(PickingRules::isFullProduct(null, null));
        self::assertFalse(PickingRules::isFullProduct('', ''));
        self::assertFalse(PickingRules::isFullProduct('  ', '  '));
    }

    public function testStockSummaryKeepsFullApartAndSortsWarehousesByStock(): void
    {
        $isFull = static fn (string $type, string $name): bool => $type === 'fulfillment';
        $summary = PickingRules::stockSummary([
            ['inventory_id' => 3, 'name' => 'Galpão B', 'type' => 'stock', 'available' => '2'],
            ['inventory_id' => 1, 'name' => 'Galpão A', 'type' => 'stock', 'available' => '10.5'],
            ['inventory_id' => 9, 'name' => 'Full', 'type' => 'fulfillment', 'available' => '7'],
        ], $isFull);

        self::assertSame([
            ['id' => 1, 'name' => 'Galpão A', 'available' => 10.5],
            ['id' => 3, 'name' => 'Galpão B', 'available' => 2.0],
        ], $summary['warehouses']);
        self::assertSame(12.5, $summary['own']);
        self::assertSame(7.0, $summary['full']);
    }

    public function testStockSummaryWithoutFullInventoryReportsNullFull(): void
    {
        $summary = PickingRules::stockSummary([], static fn (): bool => false);

        self::assertSame(['warehouses' => [], 'own' => 0.0, 'full' => null], $summary);
    }
}
