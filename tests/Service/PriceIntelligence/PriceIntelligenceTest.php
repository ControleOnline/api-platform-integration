<?php

namespace ControleOnline\Tests\Service\PriceIntelligence;

use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Library\PriceIntelligence\ChannelFees;
use ControleOnline\Library\PriceIntelligence\Comparison;
use ControleOnline\Library\PriceIntelligence\CompetitorSource;
use ControleOnline\Library\PriceIntelligence\CompetitorSourceException;
use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;
use ControleOnline\Library\PriceIntelligence\MarginCalculator;
use ControleOnline\Library\PriceIntelligence\ProductMatcher;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use ControleOnline\Service\PriceIntelligence\CompetitorPriceService;
use ControleOnline\Service\PriceIntelligence\SupplierItems;
use ControleOnline\Service\PriceIntelligence\WhatsAppCatalogService;
use ControleOnline\Tests\Support\InMemoryQuoteStore;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#576/#577/#604. Fake sources and HTTP, in-memory orders, no network. */
class PriceIntelligenceTest extends TestCase
{
    private function settings(array $raw = []): array
    {
        return IntelligenceSettings::normalize($raw);
    }

    /** Fee sync snapshot (config "mercado-livre-fees"); same fixture as ChannelPricingTest (tests are not autoloaded in CI). */
    private function snapshot(): array
    {
        return [
            'commission_by_listing_type' => ['gold_special' => ['avg' => 17.0]],
            'shipping_by_logistic' => ['cross_docking' => ['avg' => 20.0, 'count' => 5]],
            'fixed_fee_bands' => ['cross_docking' => [['price_from' => 0.0, 'price_to' => 78.99, 'fixed_fee' => 6.5], ['price_from' => 79.0, 'price_to' => null, 'fixed_fee' => 0.0]]],
            'free_shipping_threshold' => 79.0,
        ];
    }

    /** Mercado Livre fees as read by the fee sync (17%, R$6.50 below R$79, R$20 seller shipping from R$79) + no tax. */
    private function mercadoLivre(): array
    {
        return ['tax_percent' => 0.0] + ChannelFees::mercadoLivre($this->snapshot());
    }

    private function item(string $ref, string $name, float $price): array
    {
        return ['ref' => $ref, 'source' => 'ComprasParaguai', 'name' => $name, 'price_brl' => $price, 'price_usd' => round($price / 5, 2), 'category' => 'perfume', 'imported' => true];
    }

    public function testMatcherRequiresSameVolumeAndMostWords(): void
    {
        $name = 'Perfume Afnan 9PM Elixir Masculino 100ML';
        self::assertTrue(ProductMatcher::matches($name, 'Perfume Afnan 9pm Elixir 100 ml Masculino Original'));
        self::assertFalse(ProductMatcher::matches($name, 'Perfume Afnan 9pm Elixir Masculino 50ml'));
        self::assertFalse(ProductMatcher::matches($name, 'Kit Perfume Afnan 9pm Elixir Masculino 100ml'));
        self::assertFalse(ProductMatcher::matches($name, 'Perfume Armaf Club de Nuit 100ml Masculino'));
    }

    public function testMarginMatchesTheHandCalculation(): void
    {
        $settings = $this->settings(['cost' => ['import_tax_percent' => 50, 'freight_per_unit' => 10]]);
        // 148.41 + 74.21 tax + 10 freight = 232.62
        $cost = MarginCalculator::landedCost(['price_brl' => 148.41, 'price_usd' => 28.0], $settings['cost'], 'perfume');
        self::assertSame(232.62, $cost['landed_cost']);
        self::assertSame(['requires_invoice', 'requires_anvisa'], $cost['warnings']);
        // 297.50 - 232.62 - 17% (50.58) - no fixed fee above 79 - 20 shipping = -5.70
        $margin = MarginCalculator::margin(297.50, $cost['landed_cost'], $this->mercadoLivre());
        self::assertSame(-5.7, $margin['profit']);
        self::assertSame(-1.92, $margin['margin_percent']);
        $floor = MarginCalculator::priceFor(0, $cost['landed_cost'], $this->mercadoLivre());
        self::assertSame(304.37, $floor);
        self::assertEqualsWithDelta(0, MarginCalculator::margin($floor, $cost['landed_cost'], $this->mercadoLivre())['profit'], 0.02);
        self::assertNull(MarginCalculator::priceFor(90, 10.0, $this->mercadoLivre()));
        self::assertContains('unit_above_land_quota', MarginCalculator::landedCost(['price_brl' => 3000, 'price_usd' => 600], $settings['cost'])['warnings']);
        self::assertNotContains('requires_invoice', MarginCalculator::landedCost(['price_brl' => 10], $settings['cost'], '', false)['warnings']);
    }

    public function testComparisonPicksTheBestChannelAndFlagsCostDrop(): void
    {
        $settings = $this->settings();
        $items = [$this->item('a', 'A', 100.0) + ['previous_price_brl' => 120.0], $this->item('b', 'B', 100.0)];
        $competitor = ['mercadolivre' => ['a' => ['price' => 200.0]], 'shopee' => ['a' => ['price' => 260.0]]];
        $rows = Comparison::opportunities($items, $competitor, $settings, ['mercadolivre' => ChannelFees::mercadoLivre($this->snapshot()), 'shopee' => null, 'amazon' => null]);

        self::assertSame(['a', 'b'], array_column($rows, 'ref'));
        // Shopee fees are not read from its API yet: shown, never calculated, never the best channel.
        self::assertSame('mercadolivre', $rows[0]['best_channel']);
        self::assertSame('no_channel_fees', $rows[0]['channels'][1]['status']);
        self::assertArrayNotHasKey('profit', $rows[0]['channels'][1]);
        // 200 - 100 cost - 17% (34) - 20 shipping = 46 (23%)
        self::assertSame(46.0, $rows[0]['best_profit']);
        self::assertSame(200.0, $rows[0]['channels'][0]['target_price']);
        self::assertTrue($rows[0]['worth_buying']);
        self::assertTrue($rows[0]['cost_dropped']);
        self::assertNull($rows[1]['worth_buying']);
    }

    public function testCollectionKeepsOneCompetitorOrderPerChannelAndRespectsRegisteredSellers(): void
    {
        $store = new InMemoryQuoteStore();
        $service = new CompetitorPriceService($store);
        $source = new class implements CompetitorSource {
            public int $calls = 0;

            public function channel(): string
            {
                return 'mercadolivre';
            }

            public function offers(int $companyId, string $name): array
            {
                $this->calls++;
                if ($name === 'Bloqueado') {
                    throw new CompetitorSourceException('mercadolivre_http_429', true);
                }

                return [['title' => $name, 'price' => 150.0, 'seller' => '9', 'url' => null], ['title' => $name, 'price' => 120.0, 'seller' => '1', 'url' => null]];
            }
        };
        $settings = $this->settings(['channels' => ['mercadolivre' => ['only_registered' => true, 'competitors' => [['name' => 'Loja X', 'seller_id' => '9']]]]]);
        $now = new \DateTimeImmutable('2026-12-31 10:00:00');
        $items = [$this->item('a', 'A', 100.0)];

        $service->collect(7, $source, $items, $settings, true, $now);
        self::assertSame([], $store->orders);

        $service->collect(7, $source, $items, $settings, false, $now);
        self::assertSame(['competitor_price'], array_column($store->orders, 'type'));
        self::assertSame(150.0, $service->prices(7, 'mercadolivre')['a']['price']);
        self::assertSame('Loja X', $service->prices(7, 'mercadolivre')['a']['seller']);
        self::assertSame(0, $service->collect(7, $source, $items, $settings, false, $now)['read'], 'not due again');

        $stopped = $service->collect(7, $source, [$this->item('z', 'Bloqueado', 1.0), $this->item('y', 'Y', 1.0)], $settings, false, $now);
        self::assertSame('mercadolivre_http_429', $stopped['stopped']);

        $service->record(7, 'shopee', 'a', ['price' => 99.9], $now);
        self::assertSame(99.9, $service->prices(7, 'shopee')['a']['price']);
        self::assertCount(2, $store->orders);
    }

    public function testWhatsAppCatalogBecomesASupplierQuoteAndOnlyReads(): void
    {
        $store = new InMemoryQuoteStore();
        $service = new WhatsAppCatalogService($store, new GuzzleSupplierTransport());
        $transport = new class implements SupplierTransport {
            public array $calls = [];
            public array $products = [];

            public function request(string $method, string $url, array $headers = [], ?array $json = null): array
            {
                $this->calls[] = $method . ' ' . $url;

                return ['status' => 200, 'body' => ['products' => $this->products]];
            }
        };
        $transport->products = [
            ['id' => 'p1', 'name' => 'Perfume 100ml', 'price' => 150000, 'currency' => 'BRL'],
            ['id' => 'p2', 'name' => 'Oculto', 'price' => 1000, 'currency' => 'BRL', 'isHidden' => true],
        ];
        $map = [55 => ['whatsapp' => ['enabled' => true, 'whatsapp_number' => '5500000000000', 'session' => 'company']]];
        $gateway = ['server' => 'http://wa.test/', 'token' => 't', 'session_phone' => '5511000000000'];

        $result = $service->sync(7, $map, $gateway, false, $transport);
        self::assertSame(1, $result['55']['added']);
        self::assertSame(['GET http://wa.test/contacts/5511000000000/catalog/5500000000000'], $transport->calls);
        $items = (new SupplierItems($store))->of(7);
        self::assertSame(['WhatsAppCatalog:55:p1'], array_column($items, 'ref'));
        self::assertSame(150.0, $items[0]['price_brl']);
        self::assertFalse($items[0]['imported']);

        $transport->products = [];
        self::assertArrayHasKey('error', $service->sync(7, $map, $gateway, false, $transport)['55']);
        self::assertCount(1, (new SupplierItems($store))->of(7));
    }
}
