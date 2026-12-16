<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreFees;
use PHPUnit\Framework\TestCase;

final class MercadoLivreFeesTest extends TestCase
{
    public function testPicksTheListingTypeFromAListOrAnObject(): void
    {
        $list = [
            ['listing_type_id' => 'gold_pro', 'sale_fee_amount' => 17, 'sale_fee_details' => ['percentage_fee' => 17, 'fixed_fee' => 0]],
            ['listing_type_id' => 'gold_special', 'listing_type_name' => 'Clássico', 'sale_fee_amount' => 18.25, 'sale_fee_details' => ['percentage_fee' => 12.5, 'fixed_fee' => 6.25]],
        ];
        $fee = MercadoLivreFees::saleFee(MercadoLivreFees::pickListingPrice($list, 'gold_special'));
        self::assertSame(12.5, $fee['percentage_fee']);
        self::assertSame(6.25, $fee['fixed_fee']);
        self::assertSame(18.25, $fee['sale_fee_amount']);

        $object = ['listing_type_id' => 'gold_pro', 'sale_fee_amount' => 10, 'sale_fee_details' => ['percentage_fee' => 16]];
        self::assertSame(16.0, MercadoLivreFees::saleFee(MercadoLivreFees::pickListingPrice($object, 'gold_pro'))['percentage_fee']);
        self::assertNull(MercadoLivreFees::pickListingPrice(['message' => 'bad_request', 'status' => 400], 'gold_pro'));
        self::assertNull(MercadoLivreFees::saleFee(null));
    }

    public function testShippingCostReadsTheListCost(): void
    {
        self::assertSame(21.9, MercadoLivreFees::shippingCost(['coverage' => ['all_country' => ['list_cost' => 21.9, 'currency_id' => 'BRL']]]));
        self::assertNull(MercadoLivreFees::shippingCost(null));
    }

    public function testFixedFeeBandsGroupEqualFees(): void
    {
        $bands = MercadoLivreFees::fixedFeeBands(['9.99' => 6.25, '19.99' => 6.25, '29.99' => 6.5, '78.99' => 6.75, '79' => 0, '199' => 0]);
        self::assertCount(4, $bands);
        self::assertSame(0.0, $bands[0]['price_from']);
        self::assertSame(29.98, $bands[0]['price_to']);
        self::assertSame(29.99, $bands[1]['price_from']);
        self::assertSame(79.0, $bands[3]['price_from']);
        self::assertNull($bands[3]['price_to']);
        self::assertSame(6.5, MercadoLivreFees::fixedFeeFor($bands, 50));
        self::assertSame(0.0, MercadoLivreFees::fixedFeeFor($bands, 120));
    }

    public function testFlexCostUsesTheRegionOfTheZip(): void
    {
        $flex = MercadoLivreFees::normalizeFlex([
            'per_delivery' => '12,50',
            'regions' => [
                ['name' => 'Centro', 'zip_from' => '01000-000', 'zip_to' => '01999-999', 'cost' => 9],
                ['name' => 'inválida', 'zip_from' => '123', 'zip_to' => '456', 'cost' => 1],
            ],
        ]);
        self::assertSame(12.5, $flex['per_delivery']);
        self::assertCount(1, $flex['regions']);
        self::assertSame(9.0, MercadoLivreFees::flexCostFor($flex, '01310-100'));
        self::assertSame(12.5, MercadoLivreFees::flexCostFor($flex, '20000-000'));
        self::assertSame(12.5, MercadoLivreFees::flexCostFor($flex));
        self::assertNull(MercadoLivreFees::flexCostFor(MercadoLivreFees::normalizeFlex(null)));
    }

    public function testPackagingTotalAndOverrides(): void
    {
        $packaging = MercadoLivreFees::normalizePackaging(['items' => [
            ['name' => 'Saquinho preto', 'unit_cost' => '0,35', 'quantity' => 1],
            ['name' => 'Etiqueta', 'unit_cost' => 0.1, 'quantity' => 2],
            ['name' => '', 'unit_cost' => ''],
        ]]);
        self::assertCount(2, $packaging['items']);
        self::assertSame(0.55, MercadoLivreFees::packagingTotal($packaging));
        self::assertSame(0.0, MercadoLivreFees::packagingTotal(MercadoLivreFees::normalizePackaging(null)));
        self::assertSame(['12' => 1.2], MercadoLivreFees::normalizePackagingOverrides(['12' => '1,20', 'x' => 3, '13' => 'abc']));
    }

    public function testBreakdownComputesMargin(): void
    {
        $result = MercadoLivreFees::breakdown(100.0, 12.0, 0.0, 20.0, 'mercadolivre', 0.5, 'default', 50.0, 'estimated_half_price');
        self::assertSame(82.5, $result['total_costs']);
        self::assertSame(17.5, $result['margin']);
        self::assertSame(17.5, $result['margin_pct']);
        self::assertTrue($result['complete']);
        self::assertSame(12.0, $result['lines'][0]['amount']);

        $withTax = MercadoLivreFees::breakdown(100.0, null, null, null, 'none', 0.0, 'default', 50.0, 'product', 6.0);
        self::assertFalse($withTax['complete']);
        self::assertSame('tax', $withTax['lines'][5]['key']);
        self::assertSame(44.0, $withTax['margin']);
    }

    public function testItemLogistics(): void
    {
        $logistics = MercadoLivreFees::itemLogistics(['shipping' => ['mode' => 'me2', 'logistic_type' => 'fulfillment', 'free_shipping' => true, 'tags' => ['self_service_in']]]);
        self::assertSame('fulfillment', $logistics['logistic_type']);
        self::assertTrue($logistics['flex']);
        self::assertTrue($logistics['free_shipping']);
    }

    public function testApplyObservedRaisesFixedFeeAndShipping(): void
    {
        $row = ['logistic_type' => 'fulfillment', 'percentage_fee' => 17.0, 'fixed_fee' => 0.0, 'shipping_cost' => null];
        $result = MercadoLivreFees::applyObserved($row, ['orders' => 10, 'units' => 10, 'revenue' => 171.0, 'fees' => 79.07, 'shipping' => 45.0]);
        self::assertSame(5.0, $result['fixed_fee']);
        self::assertSame('observed', $result['fixed_fee_source']);
        self::assertSame(4.5, $result['shipping_cost']);
        self::assertSame('observed', $result['shipping_source']);

        $flex = MercadoLivreFees::applyObserved(['logistic_type' => 'self_service', 'percentage_fee' => 12.0, 'fixed_fee' => 6.65, 'shipping_cost' => null], ['units' => 2, 'revenue' => 40.0, 'fees' => 18.0, 'shipping' => 10.0]);
        self::assertSame(6.65, $flex['fixed_fee']);
        self::assertNull($flex['shipping_cost']);

        $none = MercadoLivreFees::applyObserved($row, null);
        self::assertSame(0.0, $none['fixed_fee']);
        self::assertSame('mercadolivre', $none['fixed_fee_source']);
        self::assertArrayNotHasKey('observed', $none);
    }
}
