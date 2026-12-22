<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreOrderProfit as P;
use PHPUnit\Framework\TestCase;

/** Single profit formula per order and item (api-platform-integration#407). */
class MercadoLivreOrderProfitTest extends TestCase
{
    private static function inv(string $category, float $amount, bool $paid = true, array $meta = []): array
    {
        return ['category' => $category, 'amount' => $amount, 'paid' => $paid, 'meta' => $meta];
    }

    private static function items(): array
    {
        return [
            ['order_product_id' => 1, 'product_id' => 10, 'name' => 'Camisa', 'quantity' => 1.0, 'unit_price' => 60.0],
            ['order_product_id' => 2, 'product_id' => 11, 'name' => 'Meia', 'quantity' => 2.0, 'unit_price' => 20.0],
        ];
    }

    private static function flexInvoices(): array
    {
        return [
            self::inv('sale', 100.0), self::inv('sale_fee', 14.0), self::inv('mp_fee', 5.0),
            self::inv('own_delivery', 12.0, false, ['cost_estimated' => true]),
            self::inv('product_cost', 25.0, true, ['order_product_id' => 1, 'cost_estimated' => false]),
            self::inv('packaging', 1.5, true, ['order_product_id' => 1]),
            self::inv('product_cost', 16.0, true, ['order_product_id' => 2, 'cost_estimated' => false]),
            self::inv('packaging', 1.0, true, ['order_product_id' => 2]),
        ];
    }

    public function testMultiItemFlexOrderProfitAndItemsAddUp(): void
    {
        $result = P::compute(self::flexInvoices(), self::items(), 81.0);
        $order = $result['order'];

        self::assertSame(81.0, $order['net_marketplace']);
        self::assertSame(12.0, $order['own_delivery']);
        self::assertSame(41.0, $order['product_cost']);
        self::assertSame(2.5, $order['packaging']);
        self::assertSame(55.5, $order['own_costs']);
        self::assertSame(25.5, $order['profit']);
        self::assertSame('estimated', $order['profit_kind']);
        self::assertSame(['own_delivery'], $order['estimated_components']);

        // Manual calculation: item shares of the gross sale are 60% / 40%.
        self::assertSame(14.9, $result['items'][0]['profit']); // 48.6 - 7.2 - 25 - 1.5
        self::assertSame(10.6, $result['items'][1]['profit']); // 32.4 - 4.8 - 16 - 1
        self::assertSame(5.3, $result['items'][1]['unit_profit']);
        self::assertTrue($result['checks']['items_profit_equals_order_profit']);
        self::assertSame(0.0, $result['checks']['net_difference']);
    }

    public function testRealizedWhenEverythingIsPaidAndCostsAreReal(): void
    {
        $invoices = array_values(array_filter(self::flexInvoices(), static fn (array $row): bool => $row['category'] !== 'own_delivery'));
        $result = P::compute($invoices, self::items());

        self::assertSame('realized', $result['order']['profit_kind']);
        self::assertSame(37.5, $result['order']['profit']);
        self::assertNull($result['checks']['net_difference']);
    }

    public function testPartialRefundReducesTheNetAndKeepsTheCostOfGoods(): void
    {
        $invoices = [self::inv('sale', 100.0), self::inv('refund', 30.0), self::inv('sale_fee', 8.0), self::inv('product_cost', 25.0, true, ['order_product_id' => 1])];
        $result = P::compute($invoices, [self::items()[0]]);

        self::assertSame(62.0, $result['order']['net_marketplace']);
        self::assertSame(37.0, $result['order']['profit']);
        self::assertSame(37.0, $result['items'][0]['profit']);
    }

    public function testFullRefundHasNoRevenueAndNoCostOfGoods(): void
    {
        $invoices = [self::inv('sale', 100.0), self::inv('refund', 100.0), self::inv('own_delivery', 12.0, false, ['cost_estimated' => true])];
        $result = P::compute($invoices, [self::items()[0]]);

        self::assertSame(0.0, $result['order']['net_marketplace']);
        self::assertSame(-12.0, $result['order']['profit']);
        self::assertTrue($result['checks']['items_profit_equals_order_profit']);
    }

    public function testReceivedNetCountsOnlyPaidEntriesAndIsNotTheProfit(): void
    {
        $invoices = [self::inv('sale', 100.0, false), self::inv('sale_fee', 14.0, false), self::inv('product_cost', 30.0, true, ['order_product_id' => 1])];
        $result = P::compute($invoices, [self::items()[0]]);

        self::assertSame(0.0, $result['order']['received_net']);
        self::assertSame(56.0, $result['order']['profit']);
        self::assertSame(2, $result['order']['pending_entries']);
    }

    public function testCentsAlwaysAddUpWithThreeItems(): void
    {
        $items = [
            ['order_product_id' => 1, 'product_id' => 1, 'name' => 'A', 'quantity' => 1.0, 'unit_price' => 10.0],
            ['order_product_id' => 2, 'product_id' => 2, 'name' => 'B', 'quantity' => 1.0, 'unit_price' => 10.0],
            ['order_product_id' => 3, 'product_id' => 3, 'name' => 'C', 'quantity' => 1.0, 'unit_price' => 10.0],
        ];
        $result = P::compute([self::inv('sale', 30.0), self::inv('sale_fee', 3.35), self::inv('own_delivery', 10.0)], $items);

        self::assertSame(16.65, $result['order']['profit']);
        self::assertTrue($result['checks']['items_profit_equals_order_profit']);
        self::assertSame(16.65, round(array_sum(array_column($result['items'], 'profit')), 2));
    }
}
