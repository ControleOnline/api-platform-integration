<?php

namespace ControleOnline\Tests\Service\ComprasParaguai;

use ControleOnline\Library\ComprasParaguai\ComprasParaguaiClient;
use ControleOnline\Library\ComprasParaguai\QuoteSplit;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Service\ComprasParaguai\ComprasParaguaiQuoteService;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use ControleOnline\Tests\Support\InMemoryQuoteStore;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#576: category -> two quotes (delivers in Brazil / does not). Fake HTTP, in-memory orders, no network. */
class ComprasParaguaiQuotesTest extends TestCase
{
    private InMemoryQuoteStore $store;

    private function item(int $id, float $brl, bool $br = false): array
    {
        return ['id' => $id, 'nome' => 'Caixa ' . $id, 'preco_real' => $brl, 'preco_dolar' => round($brl / 5, 2), 'link' => '/p/' . $id, 'loja_ofertas' => 3, 'ecommerce_br' => $br, 'ecommerce_br_link' => $br ? 'https://loja.test/' . $id : ''];
    }

    /** Fake transport: URL => response; records every call. */
    private function transport(array $pages): object
    {
        return new class($pages) implements SupplierTransport {
            public array $urls = [];

            public function __construct(private array $pages)
            {
            }

            public function request(string $method, string $url, array $headers = [], ?array $json = null): array
            {
                $this->urls[] = $method . ' ' . $url;

                return $this->pages[$url] ?? ['status' => 404, 'body' => null];
            }
        };
    }

    private function page(string $slug, int $n, array $rows, int $total): array
    {
        return [ComprasParaguaiClient::BASE_URL . "/$slug/?page=$n" => ['status' => 200, 'body' => ['total' => $total, 'resultados' => $rows]]];
    }

    private function service(): ComprasParaguaiQuoteService
    {
        $this->store = new InMemoryQuoteStore();

        return new ComprasParaguaiQuoteService($this->store, new GuzzleSupplierTransport());
    }

    public function testClientPaginatesUntilTheAnnouncedTotalAndNormalizesItems(): void
    {
        $transport = $this->transport(
            $this->page('caixa-de-som', 1, [$this->item(1, 183.3), $this->item(2, 206.22, true)], 3)
            + $this->page('caixa-de-som', 2, [$this->item(3, 0)], 3)
        );
        $items = (new ComprasParaguaiClient($transport, pauseMs: 0))->fetchCategory('/Caixa-de-Som/');

        self::assertCount(3, $items);
        self::assertSame(183.3, $items[0]['price_brl']);
        self::assertSame(36.66, $items[0]['price_usd']);
        self::assertTrue($items[1]['delivers_in_brazil']);
        self::assertNull($items[2]['price_brl']);
        self::assertSame(['GET https://api.comprasparaguai.com.br/caixa-de-som/?page=1', 'GET https://api.comprasparaguai.com.br/caixa-de-som/?page=2'], $transport->urls);
    }

    public function testClientStopsOnRepeatedPageAndRejectsBadSlugAndHttpErrors(): void
    {
        $transport = $this->transport($this->page('x', 1, [$this->item(1, 10)], 99) + $this->page('x', 2, [$this->item(1, 10)], 99));
        self::assertCount(1, (new ComprasParaguaiClient($transport, pauseMs: 0))->fetchCategory('x'));
        try {
            (new ComprasParaguaiClient($transport, pauseMs: 0))->fetchCategory('../etc');
            self::fail('slug accepted');
        } catch (SupplierException) {
            self::assertCount(2, $transport->urls);
        }
        $this->expectException(SupplierException::class);
        (new ComprasParaguaiClient($this->transport([]), pauseMs: 0))->fetchCategory('missing');
    }

    public function testSplitMakesTwoGroupsAndMergeKeepsThePreviousPrice(): void
    {
        $client = new ComprasParaguaiClient($this->transport($this->page('c', 1, [$this->item(1, 100, true), $this->item(2, 50)], 2)), pauseMs: 0);
        $groups = QuoteSplit::split($client->fetchCategory('c'));
        self::assertSame([1], array_keys($groups['br']));
        self::assertSame([2], array_keys($groups['nobr']));

        $stored = [1 => ['id' => '1', 'price_brl' => 90.0, 'price_usd' => 18.0], 9 => ['id' => '9', 'price_brl' => 1.0, 'price_usd' => 1.0]];
        $merged = QuoteSplit::merge($stored, $groups['br'], '2026-12-29T10:00:00-03:00');
        self::assertSame([0, 1, 1], [$merged['added'], $merged['changed'], $merged['removed']]);
        self::assertSame(90.0, $merged['items'][1]['previous_price_brl']);
        self::assertSame('cp-c-br', QuoteSplit::externalCode('c', 'br'));
        self::assertLessThanOrEqual(50, strlen(QuoteSplit::externalCode(str_repeat('a', 80), 'nobr')));
    }

    public function testDryRunWritesNothingAndSyncIsIdempotent(): void
    {
        $service = $this->service();
        $pages = $this->page('caixa-de-som', 1, [$this->item(1, 100, true), $this->item(2, 50), $this->item(3, 60)], 3);
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');

        $dry = $service->sync(7, [], true, ['caixa-de-som'], $this->transport($pages), $now);
        self::assertTrue($dry['dry_run']);
        self::assertSame(1, $dry['categories']['caixa-de-som']['br']['items']);
        self::assertSame(2, $dry['categories']['caixa-de-som']['nobr']['items']);
        self::assertSame([], $this->store->orders);

        $service->sync(7, [], false, ['caixa-de-som'], $this->transport($pages), $now);
        $service->sync(7, [], false, ['caixa-de-som'], $this->transport($pages), $now->modify('+7 days'));
        self::assertSame(['cp-caixa-de-som-br', 'cp-caixa-de-som-nobr'], array_column($this->store->orders, 'code'));
        self::assertSame(['quote', 'quote'], array_column($this->store->orders, 'type'));
        self::assertSame(['ComprasParaguai'], array_unique(array_column($this->store->orders, 'app')));
        self::assertCount(2, $this->store->info('cp-caixa-de-som-nobr')['comprasparaguai']['items']);
    }

    public function testRetriesServerErrorsAndKeepsStoredQuotesOnAnEmptyAnswer(): void
    {
        $flaky = new class implements SupplierTransport {
            public int $calls = 0;

            public function request(string $method, string $url, array $headers = [], ?array $json = null): array
            {
                return ++$this->calls < 3 ? ['status' => 503, 'body' => null] : ['status' => 200, 'body' => ['total' => 0, 'resultados' => []]];
            }
        };
        self::assertSame([], (new ComprasParaguaiClient($flaky, pauseMs: 0))->fetchCategory('c'));
        self::assertSame(3, $flaky->calls);

        $service = $this->service();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        $service->sync(7, [], false, ['c'], $this->transport($this->page('c', 1, [$this->item(2, 50)], 1)), $now);
        $result = $service->sync(7, [], false, ['c'], $this->transport($this->page('c', 1, [], 0)), $now);
        self::assertArrayHasKey('error', $result['categories']['c']);
        self::assertCount(1, $this->store->info('cp-c-nobr')['comprasparaguai']['items']);
    }

    public function testRefreshUpdatesPricesInPlaceAndKeepsHistory(): void
    {
        $service = $this->service();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        $service->sync(7, [], false, ['c'], $this->transport($this->page('c', 1, [$this->item(2, 50)], 1)), $now);
        $second = $service->sync(7, [], false, ['c'], $this->transport($this->page('c', 1, [$this->item(2, 45), $this->item(4, 10)], 2)), $now->modify('+7 days'));

        self::assertCount(1, array_filter($this->store->orders, static fn (array $o): bool => $o['code'] === 'cp-c-nobr'));
        self::assertSame([1, 1], [$second['categories']['c']['nobr']['added'], $second['categories']['c']['nobr']['changed']]);
        $items = $this->store->info('cp-c-nobr')['comprasparaguai']['items'];
        self::assertSame(45.0, $items[0]['price_brl']);
        self::assertSame(50.0, $items[0]['previous_price_brl']);
    }

    public function testFailingCategoryDoesNotTouchStoredQuotesOrOtherCategories(): void
    {
        $service = $this->service();
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        $service->sync(7, [], false, ['c'], $this->transport($this->page('c', 1, [$this->item(2, 50)], 1)), $now);
        $result = $service->sync(7, [], false, ['c', 'd'], $this->transport($this->page('d', 1, [$this->item(5, 5)], 1)), $now);

        self::assertArrayHasKey('error', $result['categories']['c']);
        self::assertSame(1, $result['categories']['d']['nobr']['items']);
        self::assertCount(1, $this->store->info('cp-c-nobr')['comprasparaguai']['items']);
    }

    public function testIsDueFollowsEnabledCategoriesAndInterval(): void
    {
        $service = $this->service();
        $settings = ['enabled' => true, 'categories' => ['c'], 'interval_days' => 7];
        $now = new \DateTimeImmutable('2026-12-29 10:00:00');
        self::assertFalse($service->isDue(7, ['categories' => ['c']], $now));
        self::assertFalse($service->isDue(7, ['enabled' => true], $now));
        self::assertTrue($service->isDue(7, $settings, $now));
        $service->sync(7, $settings, false, null, $this->transport($this->page('c', 1, [$this->item(2, 50)], 1)), $now);
        self::assertFalse($service->isDue(7, $settings, $now->modify('+6 days')));
        self::assertTrue($service->isDue(7, $settings, $now->modify('+7 days')));
        self::assertTrue($service->isDue(8, $settings, $now));
    }
}
