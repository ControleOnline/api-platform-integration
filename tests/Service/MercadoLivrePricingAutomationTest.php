<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomation as P;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#167 */
class MercadoLivrePricingAutomationTest extends TestCase
{
    public function testPicksTheRuleToWinOnMercadoLivreFirst(): void
    {
        self::assertSame('INT', P::pickRule(['rules' => [['rule_id' => 'INT_EXT'], ['rule_id' => 'INT']]]));
        self::assertSame('INT_EXT', P::pickRule(['rules' => [['rule_id' => 'int_ext']]]));
        self::assertNull(P::pickRule(null));
        self::assertNull(P::pickRule(['rules' => []]));
    }

    public function testPayloadNeedsRuleAndMinimum(): void
    {
        self::assertSame(['rule_id' => 'INT', 'min_price' => 150.0, 'max_price' => 200.0], P::payload('INT', 150, 200));
        self::assertSame(['rule_id' => 'INT', 'min_price' => 150.0, 'max_price' => 150.0], P::payload('INT', 150, 100));
        self::assertNull(P::payload(null, 150, 200));
        self::assertNull(P::payload('INT', 0, 200));
    }

    public function testSyncDetection(): void
    {
        $automation = ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 150, 'max_price' => 200];
        self::assertSame('INT', P::currentRule($automation));
        self::assertTrue(P::isInSync($automation, 150.0, 200.0));
        self::assertFalse(P::isInSync($automation, 151.0, 200.0));
        self::assertFalse(P::isInSync(null, 150.0, 200.0));
    }

    public function testSuggestedQuantityFromReplenishmentPlanning(): void
    {
        self::assertSame(510, P::suggestedQuantity(['recommendation' => ['recommendation_type' => 'REPLENISH', 'suggested_quantity' => ['type' => 'exact', 'value' => 510]]]));
        self::assertSame(40, P::suggestedQuantity(['recommendation' => ['recommendation_type' => 'REPLENISH', 'suggested_quantity' => ['type' => 'range', 'min' => 20, 'max' => 40]]]));
        self::assertSame(0, P::suggestedQuantity(['recommendation' => ['recommendation_type' => 'NO_REPLENISHMENT', 'suggested_quantity' => null]]));
        self::assertNull(P::suggestedQuantity(['recommendation' => null]));
        self::assertNull(P::suggestedQuantity(['recommendation' => ['recommendation_type' => 'REPLENISH', 'suggested_quantity' => null]]));
    }

    /** api-platform-products#48: the minimum never goes below the current listing price. */
    public function testFloorRangeKeepsTheMinimumAtOrAboveTheCurrentPrice(): void
    {
        self::assertSame([100.0, 140.0], P::floorRange(85.0, 140.0, 100.0));
        self::assertSame([120.0, 120.01], P::floorRange(120.0, 110.0, 100.0));
        self::assertSame([100.0, 100.01], P::floorRange(80.0, 90.0, 100.0));
        self::assertSame([80.0, 90.0], P::floorRange(80.0, 90.0, null));
    }

    public function testShouldRaiseOnlyWhenMinimumIsAbovePrice(): void
    {
        self::assertTrue(P::shouldRaise(6.53, 13.05));
        self::assertFalse(P::shouldRaise(39.90, 39.90));
        self::assertFalse(P::shouldRaise(39.90, 30.00));
        self::assertFalse(P::shouldRaise(0.0, 10.00));
        self::assertFalse(P::shouldRaise(10.001, 10.004));
    }

    public function testPricePayloadUsesVariationsWhenPresent(): void
    {
        self::assertSame(['price' => 13.05], P::pricePayload([], 13.051));
        self::assertSame(['variations' => [['id' => 11, 'price' => 20.0], ['id' => 12, 'price' => 20.0]]], P::pricePayload([['id' => 11], ['id' => 12]], 20));
    }

    public function testCorrectionTargetNeverBelowSnapshot(): void
    {
        self::assertSame(9.29, P::correctionTarget(39.90, 7.06, 9.29));
        self::assertSame(13.05, P::correctionTarget(13.05 + 5, 13.05, 6.53));
        self::assertNull(P::correctionTarget(13.05, 13.05, 6.53));
        self::assertNull(P::correctionTarget(20.0, 10.0, null));
        self::assertNull(P::correctionTarget(9.29, 7.0, 9.29));
    }

    public function testRelinkTargetNeedsOneSafeCandidate(): void
    {
        $closed = ['id' => 'MLB1', 'status' => 'closed', 'user_product_id' => 'UP1', 'seller_custom_field' => 'SKU1'];
        self::assertSame('MLB2', P::relinkTarget($closed, [['id' => 'MLB2', 'status' => 'active', 'user_product_id' => 'UP1']], []));
        self::assertSame('MLB3', P::relinkTarget($closed, [['id' => 'MLB3', 'status' => 'paused', 'attributes' => [['id' => 'SELLER_SKU', 'value_name' => 'SKU1']]]], []));
        self::assertNull(P::relinkTarget($closed, [['id' => 'MLB2', 'status' => 'active', 'user_product_id' => 'UP1']], ['MLB2']));
        self::assertNull(P::relinkTarget($closed, [['id' => 'MLB2', 'status' => 'active', 'user_product_id' => 'UP1'], ['id' => 'MLB4', 'status' => 'active', 'seller_custom_field' => 'SKU1']], []));
        self::assertNull(P::relinkTarget($closed, [['id' => 'MLB5', 'status' => 'closed', 'user_product_id' => 'UP1']], []));
        self::assertNull(P::relinkTarget($closed, [['id' => 'MLB6', 'status' => 'active', 'user_product_id' => 'UP9']], []));
    }

    public function testFixDueAfterHours(): void
    {
        self::assertTrue(P::fixDue(1000, 1000 + 24 * 3600, 24));
        self::assertFalse(P::fixDue(1000, 1000 + 23 * 3600, 24));
        self::assertFalse(P::fixDue(1000, 1000 + 99 * 3600, 0));
    }
}
