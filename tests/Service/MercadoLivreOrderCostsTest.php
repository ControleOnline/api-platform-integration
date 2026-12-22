<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreOrderCosts as C;
use PHPUnit\Framework\TestCase;

/** Own costs of a sale: courier, cost of goods and packaging (api-platform-integration#407). */
class MercadoLivreOrderCostsTest extends TestCase
{
    private static function items(): array
    {
        return [
            ['order_product_id' => 1, 'product_id' => 10, 'name' => 'Camisa', 'quantity' => 1.0, 'unit_price' => 60.0, 'unit_cost' => 25.0, 'cost_source' => 'supplier',
                'cost_estimated' => false, 'supplier_id' => 9, 'packaging_unit' => 1.5, 'packaging_source' => 'product'],
            ['order_product_id' => 2, 'product_id' => 11, 'name' => 'Meia', 'quantity' => 2.0, 'unit_price' => 20.0, 'unit_cost' => 8.0, 'cost_source' => 'estimated_half_price',
                'cost_estimated' => true, 'supplier_id' => null, 'packaging_unit' => 0.5, 'packaging_source' => 'default'],
        ];
    }

    private static function byKey(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $out[$entry['key']] = $entry;
        }

        return $out;
    }

    public function testFlexOrderBooksCourierCostOfGoodsAndPackagingPerItem(): void
    {
        $entries = self::byKey(C::forOrder(self::items(), ['date' => '2026-12-10', 'order_remote_id' => '2000099', 'own_delivery_cost' => 12.0]));

        self::assertSame(['own_delivery', 'cogs:1', 'packaging:1', 'cogs:2', 'packaging:2'], array_keys($entries));
        self::assertSame(12.0, $entries['own_delivery']['amount']);
        self::assertSame('courier', $entries['own_delivery']['counterparty']);
        self::assertTrue($entries['own_delivery']['cash']);
        self::assertFalse($entries['own_delivery']['paid']);
        self::assertSame('configured', $entries['own_delivery']['meta']['value_origin']);

        self::assertSame(25.0, $entries['cogs:1']['amount']);
        self::assertSame('supplier:9', $entries['cogs:1']['counterparty']);
        self::assertFalse($entries['cogs:1']['cash']);
        self::assertFalse($entries['cogs:1']['meta']['cash_effect']);
        self::assertFalse($entries['cogs:1']['meta']['cost_estimated']);
        self::assertSame('supplier', $entries['cogs:1']['meta']['cost_source']);

        self::assertSame(16.0, $entries['cogs:2']['amount']);
        self::assertTrue($entries['cogs:2']['meta']['cost_estimated']);
        self::assertSame(2.0, $entries['cogs:2']['meta']['quantity']);
        self::assertSame(1.0, $entries['packaging:2']['amount']);
        self::assertSame('self', $entries['packaging:2']['counterparty']);
        foreach ($entries as $entry) {
            self::assertSame('payable', $entry['kind']);
            self::assertSame('2026-12-10', $entry['date']);
        }
    }

    public function testCancelledOrderBooksNothing(): void
    {
        self::assertSame([], C::forOrder(self::items(), ['date' => '2026-12-10', 'cancelled' => true, 'own_delivery_cost' => 12.0]));
    }

    public function testFullyRefundedSaleKeepsOnlyTheCourier(): void
    {
        $entries = C::forOrder(self::items(), ['date' => '2026-12-10', 'fully_refunded' => true, 'own_delivery_cost' => 12.0]);

        self::assertSame(['own_delivery'], array_column($entries, 'key'));
    }

    public function testItemWithoutCostIsNotInventedAndNoCourierWithoutConfiguredCost(): void
    {
        $items = self::items();
        $items[0]['unit_cost'] = null;
        $items[0]['packaging_unit'] = 0.0;
        $entries = C::forOrder($items, ['date' => '2026-12-10', 'own_delivery_cost' => null]);

        self::assertSame(['cogs:2', 'packaging:2'], array_column($entries, 'key'));
    }

    public function testKeysAreStableAcrossRuns(): void
    {
        $context = ['date' => '2026-12-10', 'own_delivery_cost' => 12.0];

        self::assertSame(C::forOrder(self::items(), $context), C::forOrder(self::items(), $context));
    }
}
