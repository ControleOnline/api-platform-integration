<?php

namespace ControleOnline\Tests\Service\PriceIntelligence;

use ControleOnline\Library\PriceIntelligence\ChannelFees;
use ControleOnline\Library\PriceIntelligence\ChannelPricing;
use ControleOnline\Library\PriceIntelligence\CompetitorSource;
use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;
use ControleOnline\Service\PriceIntelligence\CompetitorPriceService;
use ControleOnline\Tests\Support\InMemoryQuoteStore;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#604, scope of 01/01/2027: channel fees only from the API, floor and target per channel. */
class ChannelPricingTest extends TestCase
{
    /** Fee sync snapshot shape (config "mercado-livre-fees"), values as read from the Mercado Livre API. */
    public static function snapshot(): array
    {
        return [
            'updated_at' => '2027-01-01 05:00:00',
            'commission_by_listing_type' => ['gold_special' => ['avg' => 17.0]],
            'shipping_by_logistic' => ['self_service' => ['avg' => 0.0, 'count' => 9], 'cross_docking' => ['avg' => 20.0, 'count' => 5]],
            'fixed_fee_bands' => ['cross_docking' => [
                ['price_from' => 0.0, 'price_to' => 78.99, 'fixed_fee' => 6.5],
                ['price_from' => 79.0, 'price_to' => null, 'fixed_fee' => 0.0],
            ]],
            'free_shipping_threshold' => 79.0,
        ];
    }

    public function testFeesComeOnlyFromTheApiAndMissingDataMeansNoFees(): void
    {
        $fees = ChannelFees::mercadoLivre(self::snapshot());
        self::assertSame(ChannelFees::SOURCE_MERCADO_LIVRE, $fees['source']);
        self::assertSame(17.0, $fees['fee_percent']);
        self::assertSame(20.0, $fees['shipping_cost'], 'most used logistic other than own Flex');
        self::assertNull(ChannelFees::mercadoLivre([]), 'no fee sync = no fees, never a default');
        self::assertNull(ChannelFees::mercadoLivre(['commission_by_listing_type' => ['gold_special' => ['avg' => 17.0]]]));

        $listing = ChannelFees::mercadoLivreListing(['percentage_fee' => 12.5, 'fixed_fee' => 0, 'logistic_type' => 'cross_docking', 'shipping_cost' => 18.9], self::snapshot());
        self::assertSame(12.5, $listing['fee_percent']);
        self::assertSame(18.9, $listing['shipping_cost']);
        self::assertCount(2, $listing['fixed_fee_bands']);
        self::assertNull(ChannelFees::mercadoLivreListing(['price' => 100], self::snapshot()));
        self::assertNull(ChannelFees::mercadoLivreListing(['percentage_fee' => 12.5, 'free_shipping' => true], self::snapshot()), 'seller shipping unknown');
    }

    public function testSettingsKeepNoChannelFees(): void
    {
        $settings = IntelligenceSettings::normalize(['channels' => ['shopee' => ['fee_percent' => 20, 'undercut' => 10]]]);
        self::assertSame(['mercadolivre', 'shopee', 'amazon'], array_keys($settings['channels']));
        self::assertArrayNotHasKey('fee_percent', $settings['channels']['shopee']);
        self::assertSame(10.0, $settings['channels']['shopee']['undercut']);
        self::assertNull($settings['channels']['mercadolivre']['tax_percent']);
    }

    public function testFloorAndTargetPerChannel(): void
    {
        $fees = ChannelFees::mercadoLivre(self::snapshot());
        // keep = 1 - (17% fee + 10% tax + 20% margin) = 0.53; floor = (100 cost + 20 shipping) / 0.53 = 226.42
        $plan = ChannelPricing::plan(100.0, $fees, 10.0, 20.0, 15.0, 250.0, 230.0);
        self::assertSame(ChannelPricing::OK, $plan['status']);
        self::assertSame(226.42, $plan['floor_price']);
        self::assertSame(235.0, $plan['target_price'], 'competitor 250 minus the channel adjustment of 15');
        self::assertSame(5.0, $plan['deviation']);
        self::assertSame(2.17, $plan['deviation_percent']);
        self::assertGreaterThanOrEqual(20.0, $plan['margin_after']['margin_percent']);

        $below = ChannelPricing::plan(100.0, $fees, 10.0, 20.0, 15.0, 230.0, 230.0);
        self::assertSame(ChannelPricing::FLOOR_ABOVE_COMPETITOR, $below['status']);
        self::assertSame(226.42, $below['target_price'], 'never below the floor');

        self::assertSame(ChannelPricing::NO_FEES, ChannelPricing::plan(100.0, null, 10.0, 20.0, 0, 250.0, 230.0)['status']);
        self::assertNull(ChannelPricing::plan(100.0, null, 10.0, 20.0, 0, 250.0, 230.0)['target_price']);
        self::assertSame(ChannelPricing::NO_COST, ChannelPricing::plan(null, $fees, 10.0, 20.0, 0, 250.0, 230.0)['status']);
        $noCompetitor = ChannelPricing::plan(100.0, $fees, 10.0, 20.0, 0, null, 230.0);
        self::assertSame(ChannelPricing::NO_COMPETITOR, $noCompetitor['status']);
        self::assertSame(226.42, $noCompetitor['floor_price']);
        self::assertNull($noCompetitor['target_price']);
    }

    public function testOwnListingsAreNotCompetitors(): void
    {
        $store = new InMemoryQuoteStore();
        $source = new class implements CompetitorSource {
            public function channel(): string
            {
                return 'mercadolivre';
            }

            public function offers(int $companyId, string $name): array
            {
                return [['title' => $name, 'price' => 90.0, 'seller' => '1', 'url' => null, 'item' => 'MLB1'], ['title' => $name, 'price' => 110.0, 'seller' => '2', 'url' => null, 'item' => 'MLB2']];
            }
        };
        $service = new CompetitorPriceService($store);
        $settings = IntelligenceSettings::normalize([]);
        $service->collect(7, $source, [['ref' => 'product:5', 'name' => 'Perfume 100ml', 'own_items' => ['MLB1']]], $settings, false, new \DateTimeImmutable('2027-01-01 10:00:00'));
        self::assertSame(110.0, $service->prices(7, 'mercadolivre')['product:5']['price']);
    }
}
