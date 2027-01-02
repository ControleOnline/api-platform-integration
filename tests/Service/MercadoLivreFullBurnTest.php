<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreFullBurn as Burn;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingQueueKeys as Q;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotionPilot as Pilot;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotionStep as PromotionStep;
use PHPUnit\Framework\TestCase;

/**
 * api-platform-integration#767: Full burn by proven age, burn deadline trigger and promotions in the single
 * Mercado Livre price routine. Settings are the defaults of api-platform-products#72.
 */
class MercadoLivreFullBurnTest extends TestCase
{
    private const BURN = [
        'enabled' => true,
        'ceilingBelowCostPct' => 5,
        'dailyStepPct' => 1,
        'bands' => [
            'band1' => ['fromMonths' => 0, 'toMonths' => 2, 'discountPct' => 5, 'daily' => false],
            'band2' => ['fromMonths' => 2, 'toMonths' => 4, 'discountPct' => 10, 'daily' => false],
            'band3' => ['fromMonths' => 4, 'toMonths' => 6, 'discountPct' => 15, 'daily' => true],
        ],
    ];
    private const PROMOTIONS = [
        'pilot' => true, 'targetCoveragePct' => 100, 'preferExisting' => true, 'acceptCofunded' => true,
        'manualAsException' => true, 'renewBeforeDays' => 2, 'maxSimultaneous' => 5, 'minDiscountPct' => 5,
        'maxDiscountPct' => 30, 'displayedDiscountPct' => 10, 'raiseListPrice' => true, 'raiseListPriceMaxPct' => 15,
    ];

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2027-01-02 06:10:00', new \DateTimeZone('America/Sao_Paulo'));
    }

    private static function record(int $days): array
    {
        return ['proven' => true, 'received_at' => self::now()->setTime(0, 0)->modify('-' . $days . ' days')->format('Y-m-d')];
    }

    public function testBandOneToTwoQueuesOnlyThatProduct(): void
    {
        // Three Full products already processed in band1; only product 10 crosses 60 days (2 months) today.
        $products = [
            10 => ['stocks' => [101], 'age' => self::record(60), 'processed' => 'band1'],
            11 => ['stocks' => [111], 'age' => self::record(59), 'processed' => 'band1'],
            12 => ['stocks' => [121, 122], 'age' => self::record(20), 'processed' => 'band1'],
        ];
        $due = [];
        foreach ($products as $productId => $p) {
            if (Burn::due(self::BURN, Burn::ageDays($p['age'], self::now()), $p['processed'])) {
                $due = array_merge($due, $p['stocks']);
            }
        }
        self::assertSame([101], $due);
        self::assertSame('band2', Burn::stage(self::BURN, 60));
        self::assertSame(['processing/mercadolivre/pricing/co_jaguncos/1/101'], array_keys(Q::enqueueChildren('co_jaguncos', 1, $due, 'full_burn_deadline')));

        // Once the worker processed band2 the product is not queued again until the next boundary.
        self::assertFalse(Burn::due(self::BURN, 61, 'band2'));
        self::assertFalse(Burn::due(self::BURN, 119, 'band2'));
        self::assertTrue(Burn::due(self::BURN, 120, 'band2'));
    }

    public function testDailyBandQueuesOncePerDayAndAccumulatesTheStep(): void
    {
        self::assertSame('band3:d0', Burn::stage(self::BURN, 120));
        self::assertSame('band3:d3', Burn::stage(self::BURN, 123));
        self::assertTrue(Burn::due(self::BURN, 124, 'band3:d3'));
        self::assertFalse(Burn::due(self::BURN, 123, 'band3:d3'));
        // Past the last band it stays critical and keeps stepping.
        self::assertSame('band3:d80', Burn::stage(self::BURN, 200));

        $settings = ['fullBurn' => self::BURN];
        self::assertSame(15, Burn::withDailyStep($settings, 120)['fullBurn']['bands']['band3']['discountPct']);
        self::assertEqualsWithDelta(18.0, Burn::withDailyStep($settings, 123)['fullBurn']['bands']['band3']['discountPct'], 0.0001);
        self::assertEqualsWithDelta(95.0, Burn::withDailyStep($settings, 400)['fullBurn']['bands']['band3']['discountPct'], 0.0001);
        self::assertSame(self::BURN['bands'], Burn::withDailyStep($settings, 70)['fullBurn']['bands']);
    }

    public function testWithoutProvenAgeThereIsNoBurn(): void
    {
        $now = self::now();
        // Units in Full that the operations of the last 12 months do not explain: entry date unknown.
        $unexplained = Burn::provenAge(['success' => true, 'inventory_id' => 'ABCD1234', 'operations_read' => 3,
            'age' => ['available' => 10, 'units_older_than_window' => 4, 'oldest_known_days' => 90]], $now);
        self::assertFalse($unexplained['proven']);
        self::assertSame('units_not_explained_by_operations', $unexplained['reason']);
        self::assertNull(Burn::ageDays($unexplained, $now));
        self::assertNull(Burn::stage(self::BURN, Burn::ageDays($unexplained, $now)));
        self::assertFalse(Burn::due(self::BURN, null, null));

        self::assertFalse(Burn::provenAge(['success' => false, 'error' => 'forbidden'], $now)['proven']);
        self::assertFalse(Burn::provenAge(['success' => true, 'age' => ['available' => 5, 'units_older_than_window' => 0, 'oldest_known_days' => null]], $now)['proven']);
        self::assertSame('no_stock_in_full', Burn::provenAge(['success' => true, 'age' => ['available' => 0]], $now)['reason']);
        // Burn switched off: no stage even with a proven age.
        self::assertNull(Burn::stage(['enabled' => false] + self::BURN, 90));

        // Every unit explained by real operations: proven, dated by the oldest unit still in Full.
        $proven = Burn::provenAge(['success' => true, 'inventory_id' => 'ABCD1234', 'operations_read' => 7,
            'age' => ['available' => 10, 'units_older_than_window' => 0, 'oldest_known_days' => 75]], $now);
        self::assertTrue($proven['proven']);
        self::assertSame('2026-10-19', $proven['received_at']);
        self::assertSame(75, Burn::ageDays($proven, $now));

        // A variation with stock but no proven age makes the whole product unproven.
        $merged = Burn::mergeAges([$proven, $unexplained], $now);
        self::assertFalse($merged['proven']);
        self::assertSame(75, Burn::mergeAges([$proven, ['proven' => false, 'available' => 0, 'reason' => 'no_stock_in_full']], $now)['days']);
    }

    public function testWithRealCostTheBurnNeverGoesBelowTheCeiling(): void
    {
        // Real components (products#26): cost 20 + packaging 1 + fixed fee 6, fee 14% + tax 6%, ERP minimum 40.
        $components = ['cost' => 20, 'packaging' => 1, 'fixed_fee' => 6, 'fee_pct' => 14, 'tax_pct' => 6, 'extra_tax_pct' => 0];
        $cost = Burn::costFacts($components, 'ok', 40.0, true);
        self::assertTrue($cost['cost_proven']);
        self::assertSame(40.0, $cost['total_cost']);
        self::assertSame(33.75, $cost['break_even']); // 27 / 0.80
        self::assertSame(38.0, Burn::ceiling(self::BURN, $cost)); // 40 - 5%

        // Ceiling below the break-even: the break-even wins (never sold below the known total cost).
        $tight = Burn::costFacts($components, 'ok', 34.5, true);
        self::assertSame(33.75, Burn::ceiling(self::BURN, $tight));

        // A policy minimum below the break-even is raised to it.
        $guarded = Burn::guard(['action' => 'set_minimum', 'rule' => 'full_burn', 'previous_minimum' => 40.0, 'new_minimum' => 30.0, 'floor' => 32.78], 33.75);
        self::assertSame(33.75, $guarded['new_minimum']);
        self::assertTrue($guarded['floor_blocked']);
        self::assertSame('below_total_cost', $guarded['reason']);
        self::assertSame('set_minimum', $guarded['action']);
        // The burn never raises a minimum that is already lower than its target.
        $raise = Burn::guard(['action' => 'set_minimum', 'rule' => 'full_burn', 'previous_minimum' => 40.0, 'new_minimum' => 45.0], 33.75);
        self::assertSame('none', $raise['action']);
        self::assertSame('burn_never_raises', $raise['reason']);
        self::assertSame(40.0, $raise['new_minimum']);
        $kept = Burn::guard(['action' => 'set_minimum', 'previous_minimum' => 40.0, 'new_minimum' => 38.0], 33.75);
        self::assertSame(38.0, $kept['new_minimum']);

        // No proven cost: no total cost, no ceiling; the burn stays on the ERP minimum (policy floor).
        self::assertFalse(Burn::costFacts($components, 'needs_real_cost', 40.0, true)['cost_proven']);
        self::assertFalse(Burn::costFacts($components, 'ok', 40.0, false)['cost_proven']);
        self::assertFalse(Burn::costFacts(['cost' => 20], 'ok', 40.0, true)['cost_proven']);
        self::assertNull(Burn::ceiling(self::BURN, Burn::costFacts(null, 'ok', 40.0, true)));
    }

    public function testPromotionJoinsAnExistingCampaignAboveTheFloor(): void
    {
        $entries = [
            ['type' => 'PRICE_DISCOUNT', 'status' => 'candidate', 'id' => null, 'original_price' => 50.0],
            ['type' => 'DEAL', 'id' => 'P-MLB1', 'status' => 'candidate', 'original_price' => 50.0, 'min_discounted_price' => 35.0, 'max_discounted_price' => 47.5],
        ];
        $plan = Pilot::plan(self::PROMOTIONS, $entries, 40.0, null, null, self::now());
        self::assertSame('join', $plan['action']);
        self::assertSame(['promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 45.0], $plan['request']);

        // Burn target lower than the displayed discount: goes down to it, never below the floor.
        self::assertSame(41.0, Pilot::plan(self::PROMOTIONS, $entries, 41.0, 38.0, null, self::now())['request']['deal_price']);
        // Floor above the smallest allowed discount: no join, the product is reported out of promotion.
        $blocked = Pilot::plan(self::PROMOTIONS, $entries, 48.0, null, null, self::now());
        self::assertSame('none', $blocked['action']);
        self::assertSame('floor_blocks_discount', $blocked['reason']);
        // Only the manual individual discount available: never created by the routine.
        self::assertSame('no_campaign', Pilot::plan(self::PROMOTIONS, [$entries[0]], 40.0, null, null, self::now())['reason']);
        self::assertSame('pilot_off', Pilot::plan(['pilot' => false] + self::PROMOTIONS, $entries, 40.0, null, null, self::now())['reason']);
    }

    public function testPromotionWritesOnlyWithThePilotSavedByTheCompany(): void
    {
        self::assertFalse(PromotionStep::companyHasPromotionPilot(null));
        self::assertFalse(PromotionStep::companyHasPromotionPilot('{"strategy":"match"}'));
        self::assertFalse(PromotionStep::companyHasPromotionPilot('{"promotions":{"pilot":false}}'));
        self::assertTrue(PromotionStep::companyHasPromotionPilot('{"promotions":{"pilot":true}}'));
        self::assertTrue(PromotionStep::companyHasPromotionPilot(null, '{"7":{"promotions":{"pilot":"1"}}}', 7));
        // The product override wins over the company.
        self::assertFalse(PromotionStep::companyHasPromotionPilot('{"promotions":{"pilot":true}}', ['7' => ['promotions' => ['pilot' => false]]], 7));
    }

    public function testPromotionBelowTheFloorIsLeftAndActiveOneIsKept(): void
    {
        $below = [['type' => 'SELLER_CAMPAIGN', 'id' => 'C-9', 'status' => 'started', 'price' => 36.0, 'original_price' => 50.0]];
        $plan = Pilot::plan(self::PROMOTIONS, $below, 40.0, null, null, self::now());
        self::assertSame('leave', $plan['action']);
        self::assertSame('C-9', $plan['promotion_id']);

        $active = [['type' => 'DEAL', 'id' => 'P-1', 'status' => 'started', 'price' => 45.0, 'finish_date' => '2027-01-20T00:00:00']];
        self::assertSame('already_in_promotion', Pilot::plan(self::PROMOTIONS, $active, 40.0, null, null, self::now())['reason']);

        // Active one ends within renewBeforeDays: the next campaign is joined (renewal).
        $ending = [
            ['type' => 'DEAL', 'id' => 'P-1', 'status' => 'started', 'price' => 45.0, 'finish_date' => '2027-01-03T00:00:00'],
            ['type' => 'DEAL', 'id' => 'P-2', 'status' => 'candidate', 'original_price' => 50.0],
        ];
        $renew = Pilot::plan(self::PROMOTIONS, $ending, 40.0, null, null, self::now());
        self::assertSame('join', $renew['action']);
        self::assertSame('renew', $renew['reason']);

        // Cofunded campaigns are skipped when the company does not accept them.
        $cofunded = [['type' => 'DEAL', 'id' => 'P-3', 'status' => 'candidate', 'original_price' => 50.0, 'meli_percentage' => 3]];
        self::assertSame('no_campaign', Pilot::plan(['acceptCofunded' => false] + self::PROMOTIONS, $cofunded, 40.0, null, null, self::now())['reason']);
    }

    public function testStoredAgeAndStateFitExtraDataValue(): void
    {
        // A Full listing with variations: one inventory record each. Stored raw, this JSON passes varchar(255).
        $inventories = [];
        foreach (['ABCD12345', 'EFGH67890', 'IJKL24680', 'MNOP13579'] as $i => $inventoryId) {
            $inventories[] = Burn::provenAge(['success' => true, 'operations_read' => 12,
                'age' => ['available' => 10 + $i, 'units_older_than_window' => 0, 'oldest_known_days' => 40 + $i],
                'inventory_id' => $inventoryId], self::now());
        }
        $record = ['item_id' => 'MLB1234567890'] + Burn::mergeAges($inventories, self::now());
        self::assertGreaterThan(Burn::STORED_MAX_LENGTH, strlen((string) json_encode($record)));

        $stored = Burn::storable($record, true);
        self::assertLessThanOrEqual(Burn::STORED_MAX_LENGTH, strlen($stored));
        $back = json_decode($stored, true);
        self::assertSame(43, Burn::ageDays($back, self::now()));
        self::assertSame($record['read_at'], $back['read_at']);
        self::assertSame(4, $back['inventories']);

        $unproven = ['item_id' => 'MLB1234567890'] + Burn::mergeAges([Burn::provenAge(['success' => true,
            'age' => ['available' => 3, 'units_older_than_window' => 2], 'inventory_id' => 'ABCD12345'], self::now())], self::now());
        $back = json_decode(Burn::storable($unproven, true), true);
        self::assertFalse($back['proven']);
        self::assertSame('units_not_explained_by_operations', $back['reason']);
        self::assertNull(Burn::ageDays($back, self::now()));

        $state = ['stage' => 'band3:2027-01-02', 'reference_price' => 12345.67, 'age_days' => 150, 'new_minimum' => 9876.54, 'processed_at' => self::now()->format('c')];
        self::assertSame($state, json_decode(Burn::storable($state, false), true));
    }
}
