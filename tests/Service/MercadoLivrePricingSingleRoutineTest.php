<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomation as P;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingQueueKeys as Q;
use PHPUnit\Framework\TestCase;

/**
 * api-platform-integration#664: one routine owns the Mercado Livre price. The daily routine no longer sweeps every
 * price, a trigger queues only the affected stocks in Firebase, and an estimated cost never sets a price (the
 * snapshot floor that raised the Full burn listing MLB7590791604 from R$ 39,90 back to R$ 45,58 is gone).
 */
class MercadoLivrePricingSingleRoutineTest extends TestCase
{
    public function testEstimatedOrUnknownCostNeverSetsAPrice(): void
    {
        // The dragão case: cost still estimated, snapshot floor active -> held, never raised to the old floor.
        self::assertFalse(P::hasRealCost('estimated_ml_listing', true));
        self::assertFalse(P::hasRealCost('estimated_product_price', false));
        self::assertFalse(P::hasRealCost('estimated', false));
        self::assertFalse(P::hasRealCost(null, false));
        self::assertFalse(P::hasRealCost('', false));
        self::assertFalse(P::hasRealCost('null', false));
        // A real cost with the old floor flag still set is held too: the floor only exists for estimated costs.
        self::assertFalse(P::hasRealCost('supplier', true));
    }

    public function testRealCostFollowsTheMinimumPriceRule(): void
    {
        self::assertTrue(P::hasRealCost('supplier', false));
        self::assertTrue(P::hasRealCost('real_csv', false));
        self::assertTrue(P::hasRealCost('purchase', false));
        self::assertTrue(P::hasRealCost(' Supplier ', false));
    }

    public function testTheMinimumIsNoLongerLiftedToTheSnapshotFloor(): void
    {
        // Real-cost range: nothing but the ERP minimum (and max > min) reaches Mercado Livre.
        self::assertSame([39.9, 39.91], P::floorRange(39.9, 39.9, null));
        // Raise-only fallback without automation: only when the minimum is above the live price, never above it.
        self::assertFalse(P::shouldRaise(45.58, 39.9));
        self::assertTrue(P::shouldRaise(39.9, 41.43));
        // Lowering correction never raises.
        self::assertNull(P::correctionTarget(39.9, 0.0, 45.58));
        self::assertSame(45.58, P::correctionTarget(50.0, 0.0, 45.58));
    }

    public function testQueueKeepsOneEntryPerStockOfTheTenantAndCompany(): void
    {
        $children = Q::enqueueChildren('co_jaguncos', 1, [12, '7', 12, 0, -3, 'x'], 'erp_price_range_changed');

        self::assertSame([
            'processing/mercadolivre/pricing/co_jaguncos/1/7',
            'processing/mercadolivre/pricing/co_jaguncos/1/12',
        ], array_keys($children));
        self::assertSame('erp_price_range_changed', $children['processing/mercadolivre/pricing/co_jaguncos/1/7']['reason']);
        self::assertSame(['.sv' => 'timestamp'], $children['processing/mercadolivre/pricing/co_jaguncos/1/7']['queuedAt']);
        self::assertSame([], Q::enqueueChildren('co_jaguncos', 1, [], 'erp_price_range_changed'));
    }

    public function testQueueLivesOutsideTheDeviceTree(): void
    {
        self::assertStringStartsNotWith('tenants/', Q::tenantPath('co_jaguncos'));
        self::assertSame('co~2Edev', Q::tenantKey('co.dev'));
    }

    public function testAckRemovesOnlyTheProcessedStocks(): void
    {
        self::assertSame([
            'processing/mercadolivre/pricing/t/3/5' => null,
            'processing/mercadolivre/pricing/t/3/9' => null,
        ], Q::ackChildren('t', 3, [9, 5, 5]));
    }

    public function testPendingIsReadPerCompany(): void
    {
        $node = [
            '3' => ['9' => ['reason' => 'a'], '5' => ['reason' => 'b']],
            '1' => ['40' => ['reason' => 'c']],
            'junk' => ['1' => []],
            '2' => 'not-a-node',
            '4' => [],
        ];

        self::assertSame([1 => [40], 3 => [5, 9]], Q::parsePending($node));
        self::assertSame([], Q::parsePending(null));
    }

    public function testDailyReplenishmentRoutineNoLongerTouchesPrices(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Service/MercadoLivre/MercadoLivreFullReplenishmentRoutine.php');

        self::assertStringNotContainsString('PricingAutomationService', $source);
        self::assertStringNotContainsString('syncCompany', $source);
    }
}
