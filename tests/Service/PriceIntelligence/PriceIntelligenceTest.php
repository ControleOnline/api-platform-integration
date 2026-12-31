<?php

namespace ControleOnline\Tests\Service\PriceIntelligence;

use ControleOnline\Library\Dropshipping\SupplierTransport;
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
        $settings = IntelligenceSettings::normalize($raw);
        $settings['channels']['mercadolivre']['fee_percent'] ??= 17.0;

        return $settings;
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
        $margin = MarginCalculator::margin(297.50, $cost['landed_cost'], $settings['channels']['mercadolivre']);
        self::assertSame(-5.7, $margin['profit']);
        self::assertSame(-1.92, $margin['margin_percent']);
        $floor = MarginCalculator::priceFor(0, $cost['landed_cost'], $settings['channels']['mercadolivre']);
        self::assertSame(304.37, $floor);
        self::assertEqualsWithDelta(0, MarginCalculator::margin($floor, $cost['landed_cost'], $settings['channels']['mercadolivre'])['profit'], 0.02);
        self::assertNull(MarginCalculator::priceFor(90, 10.0, $settings['channels']['mercadolivre']));
        self::assertContains('unit_above_land_quota', MarginCalculator::landedCost(['price_brl' => 3000, 'price_usd' => 600], $settings['cost'])['warnings']);
        self::assertNotContains('requires_invoice', MarginCalculator::landedCost(['price_brl' => 10], $settings['cost'], '', false)['warnings']);
    }

    public function testComparisonPicksTheBestChannelAndFlagsCostDrop(): void
    {
        $settings = $this->settings();
        $items = [$this->item('a', 'A', 100.0) + ['previous_price_brl' => 120.0], $this->item('b', 'B', 100.0)];
        $rows = Comparison::opportunities($items, [
            'mercadolivre' => ['a' => ['price' => 200.0]],
            'shopee' => ['a' => ['price' => 260.0]],
        ], $settings);

        self::assertSame(['a', 'b'], array_column($rows, 'ref'));
        self::assertSame('shopee', $rows[0]['best_channel']);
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
