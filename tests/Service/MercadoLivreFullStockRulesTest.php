<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreFullStockRules as R;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#694: the ERP Full warehouse follows the units Mercado Livre has available in Full. */
class MercadoLivreFullStockRulesTest extends TestCase
{
    public function testInventoryIdsComeFromVariationsFirst(): void
    {
        self::assertSame(['ROXP02101'], R::inventoryIds(['id' => 'MLB6756296414', 'inventory_id' => 'ROXP02101', 'variations' => []]));
        self::assertSame(['AAA1', 'BBB2'], R::inventoryIds([
            'inventory_id' => 'PARENT',
            'variations' => [['inventory_id' => 'AAA1'], ['inventory_id' => 'BBB2'], ['inventory_id' => 'AAA1'], ['id' => 1]],
        ]));
        self::assertSame([], R::inventoryIds(['id' => 'MLB1', 'inventory_id' => null]));
    }

    public function testAvailableOfTheFulfillmentStockAnswer(): void
    {
        self::assertSame(4, R::availableOf(['inventory_id' => 'ROXP02101', 'total' => 4, 'available_quantity' => 4, 'not_available_quantity' => 0]));
        self::assertSame(0, R::availableOf(['available_quantity' => -1]));
        self::assertNull(R::availableOf(['status' => 404, 'error' => 'seller_product_not_found']));
        self::assertNull(R::availableOf(null));
    }

    public function testQuantitiesSumTheInventoriesAndSkipWhatCouldNotBeRead(): void
    {
        $ml = R::quantities(
            [2249 => ['ROXP02101'], 10 => ['A', 'B', 'A'], 11 => ['A', 'FAIL'], 12 => []],
            ['ROXP02101' => 4, 'A' => 2, 'B' => 3, 'FAIL' => null]
        );

        self::assertSame([2249 => 4, 10 => 5], $ml);
    }

    /** Prod 29/12: loaded 5, two inbounds (+1, +7) the ERP never saw, 9 sales: ERP -4, ML 4. */
    public function testNegativeFullBalanceTakesTheMercadoLivreQuantity(): void
    {
        self::assertSame(
            [['product_id' => 2249, 'erp' => -4.0, 'ml' => 4]],
            R::adjustments([2249 => -4.0], [2249 => 4], [])
        );
    }

    public function testOnlyWhatDiffersIsWritten(): void
    {
        $changes = R::adjustments(
            [1 => 3.0, 2 => 0.0, 3 => 5.0],
            [1 => 3, 2 => 0, 3 => 2, 4 => 0, 5 => 6],
            []
        );

        self::assertSame([
            ['product_id' => 3, 'erp' => 5.0, 'ml' => 2],
            ['product_id' => 5, 'erp' => null, 'ml' => 6],
        ], $changes);
    }

    public function testProductSoldInFullMinutesAgoWaitsForTheNextRun(): void
    {
        // ML confirms the sale some minutes after the order: its number may still have the unit the ERP took out.
        self::assertSame([], R::adjustments([2249 => 3.0], [2249 => 4], [2249]));
        self::assertSame(
            [['product_id' => 7, 'erp' => 1.0, 'ml' => 9]],
            R::adjustments([2249 => 3.0, 7 => 1.0], [2249 => 4, 7 => 9], [2249])
        );
    }

    public function testRunsOncePerInterval(): void
    {
        $now = strtotime('2026-12-29 21:00:00');
        self::assertTrue(R::isDue(null, 3600, $now));
        self::assertTrue(R::isDue('', 3600, $now));
        self::assertTrue(R::isDue('2026-12-29 20:00:00', 3600, $now));
        self::assertFalse(R::isDue('2026-12-29 20:30:00', 3600, $now));
    }
}
