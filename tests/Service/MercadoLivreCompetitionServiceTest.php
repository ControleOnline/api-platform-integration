<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreCompetitionService;
use ControleOnline\Service\MercadoLivre\MercadoLivreCompetitionStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Reading, storing and reporting the catalog competition (api-platform-integration#413). Mercado Livre is mocked. */
final class MercadoLivreCompetitionServiceTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivreCompetitionStore&MockObject $store;
    private MercadoLivreCompetitionService $service;
    private People $provider;
    /** @var array<int, array<string, mixed>> productId => saved snapshot */
    private array $saved = [];
    /** @var list<array{product_id: int, item_id: string, product: ?string, sku: ?string}> */
    private array $listings = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->store = $this->createMock(MercadoLivreCompetitionStore::class);
        $this->service = new MercadoLivreCompetitionService($this->client, $this->store);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        $this->saved = [];
        $this->listings = [
            ['product_id' => 1, 'item_id' => 'MLB1', 'product' => 'Alto-falante', 'sku' => 'AF1'],
            ['product_id' => 2, 'item_id' => 'MLB2', 'product' => 'Tweeter', 'sku' => 'TW2'],
        ];
        $this->store->method('linkedListings')->willReturnCallback(fn (): array => $this->listings);
        $this->store->method('find')->willReturnCallback(fn (int $id): ?array => $this->saved[$id] ?? null);
        $this->store->method('save')->willReturnCallback(function (int $id, array $snapshot): void {
            $this->saved[$id] = $snapshot;
        });
        $this->store->method('rows')->willReturnCallback(function (): array {
            return array_map(fn (array $l): array => $l + ['snapshot' => $this->saved[$l['product_id']] ?? null, 'minimum_price' => 80.0], $this->listings);
        });
    }

    /** @param array<string, array{0: ?array, 1?: ?array}> $answers path => [body, lastError] */
    private function ml(array $answers, array &$paths = []): void
    {
        $last = null;
        $this->client->method('requestApi')->willReturnCallback(function (string $method, string $path, array $options) use ($answers, &$paths, &$last): ?array {
            $paths[] = [$method, $path, $options['query'] ?? null];
            [$body, $error] = ($answers[$path] ?? [null, ['status' => 500, 'body' => []]]) + [1 => null];
            $last = $error;

            return $body;
        });
        $this->client->method('getLastError')->willReturnCallback(function () use (&$last): ?array {
            return $last;
        });
    }

    public function testReadItemAsksPriceToWinV2OfTheSiteAndStoresTheSnapshot(): void
    {
        $paths = [];
        $this->ml(['/items/MLB1/price_to_win' => [['status' => 'competing', 'current_price' => 120, 'price_to_win' => 100, 'winner' => ['item_id' => 'MLB9', 'price' => 100]]]], $paths);

        $result = $this->service->readItem($this->provider, 'mlb1');

        self::assertSame(['GET', '/items/MLB1/price_to_win', ['siteId' => 'MLB', 'version' => 'v2']], $paths[0]);
        self::assertTrue($result['success']);
        self::assertSame('competing', $result['status']);
        self::assertSame(20.0, $result['difference']);
        self::assertNotNull($result['read_at']);
        self::assertSame('competing', $this->saved[1]['status']);
        self::assertSame($result['read_at'], $this->saved[1]['losing_since']);
        self::assertArrayNotHasKey('success', $this->saved[1]);
    }

    public function testItemOutsideTheCatalogIsNoDataAndNeverWinning(): void
    {
        $this->ml(['/items/MLB1/price_to_win' => [null, ['status' => 404, 'body' => ['message' => 'item not found in catalog']]]]);

        $result = $this->service->readItem($this->provider, 'MLB1');

        self::assertTrue($result['success']);
        self::assertSame('no_data', $result['status']);
        self::assertSame('not_in_catalog', $result['no_data_reason']);
        self::assertFalse($result['losing']);
        self::assertSame('no_data', $this->saved[1]['status']);
    }

    public function testTransportAndRateLimitErrorsAreErrorsAndKeepThePreviousReading(): void
    {
        $this->saved[1] = ['status' => 'winning', 'read_at' => '2026-12-21T10:00:00+00:00', 'item_id' => 'MLB1'];
        $this->ml(['/items/MLB1/price_to_win' => [null, ['status' => 429, 'body' => ['message' => 'too many requests']]]]);

        $result = $this->service->readItem($this->provider, 'MLB1');

        self::assertFalse($result['success']);
        self::assertSame('mercadolivre_error', $result['error']);
        self::assertSame(429, $result['http_status']);
        self::assertSame('winning', $this->saved[1]['status'], 'a failed read must not overwrite the last reading');
    }

    public function testInvalidItemIdIsRejectedWithoutCallingMercadoLivre(): void
    {
        $this->client->expects(self::never())->method('requestApi');

        $result = $this->service->readItem($this->provider, '../users/me');

        self::assertFalse($result['success']);
        self::assertSame('invalid_item_id', $result['error']);
    }

    public function testReadWithOffersAddsTheCatalogOffersAndOurPrice(): void
    {
        $paths = [];
        $this->ml([
            '/items/MLB1/price_to_win' => [['status' => 'competing', 'price_to_win' => 100]],
            '/products/MLB77/items' => [['results' => [['item_id' => 'MLB5', 'seller_id' => 5, 'price' => 100], ['item_id' => 'MLB1', 'seller_id' => 1, 'price' => 120]]]],
        ], $paths);
        $this->client->method('getItem')->willReturn(['id' => 'MLB1', 'price' => 120, 'catalog_product_id' => 'MLB77']);

        $result = $this->service->readItem($this->provider, 'MLB1', true);

        self::assertSame('MLB77', $result['catalog_product_id']);
        self::assertSame(120.0, $result['our_price']);
        self::assertTrue($result['catalog_offers']['available']);
        self::assertSame(2, $result['catalog_offers']['our_position']);
        self::assertSame(100.0, $result['catalog_offers']['cheapest_price']);
        self::assertArrayNotHasKey('catalog_offers', $this->saved[1], 'offers are live data, not stored');
    }

    public function testOffersAreUnavailableForAListingWithoutCatalogProduct(): void
    {
        $this->ml(['/items/MLB1/price_to_win' => [null, ['status' => 404, 'body' => []]]]);
        $this->client->method('getItem')->willReturn(['id' => 'MLB1', 'price' => 50]);

        $result = $this->service->readItem($this->provider, 'MLB1', true);

        self::assertFalse($result['catalog_offers']['available']);
        self::assertSame('item_without_catalog_product', $result['catalog_offers']['reason']);
    }

    public function testStatusTransitionsKeepTheSinceDates(): void
    {
        $this->ml(['/items/MLB1/price_to_win' => [['status' => 'winning', 'current_price' => 90, 'price_to_win' => 90]]]);
        $first = $this->service->readItem($this->provider, 'MLB1');
        self::assertFalse($first['started_losing'], 'first reading is not a transition');
        self::assertNull($first['losing_since']);

        $answers = ['/items/MLB1/price_to_win' => [['status' => 'competing', 'current_price' => 90, 'price_to_win' => 80]]];
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('requestApi')->willReturn($answers['/items/MLB1/price_to_win'][0]);
        $service = new MercadoLivreCompetitionService($client, $this->store);

        $second = $service->readItem($this->provider, 'MLB1');
        self::assertTrue($second['started_losing']);
        self::assertSame('winning', $second['previous_status']);
        self::assertSame($second['read_at'], $second['losing_since']);

        $third = $service->readItem($this->provider, 'MLB1');
        self::assertFalse($third['started_losing']);
        self::assertSame($second['losing_since'], $third['losing_since'], 'still losing: the since date is kept');
    }

    public function testSyncReadsOldestFirstStopsOnRateLimitAndReportsWhatStarted(): void
    {
        $this->saved[1] = ['status' => 'winning', 'read_at' => '2026-12-21T12:00:00+00:00', 'item_id' => 'MLB1'];
        $this->saved[2] = ['status' => 'winning', 'read_at' => '2026-12-21T08:00:00+00:00', 'item_id' => 'MLB2'];
        $order = [];
        $this->client->method('requestApi')->willReturnCallback(function (string $method, string $path) use (&$order): ?array {
            $order[] = $path;

            return ['status' => 'competing', 'current_price' => 100, 'price_to_win' => 90];
        });

        $summary = $this->service->syncCompany($this->provider, 10, null, false);

        self::assertSame(['/items/MLB2/price_to_win', '/items/MLB1/price_to_win'], $order, 'oldest reading first');
        self::assertSame(2, $summary['read']);
        self::assertSame(['MLB2', 'MLB1'], $summary['started_losing']);
        self::assertNull($summary['stopped']);
    }

    public function testSyncStopsOnRateLimitWithoutLoop(): void
    {
        $calls = 0;
        $this->client->method('requestApi')->willReturnCallback(function () use (&$calls): ?array {
            $calls++;

            return null;
        });
        $this->client->method('getLastError')->willReturn(['status' => 429, 'body' => []]);

        $summary = $this->service->syncCompany($this->provider, 10, null, false);

        self::assertSame(1, $calls);
        self::assertSame('rate_limited', $summary['stopped']);
        self::assertSame(1, $summary['failed']);
        self::assertSame(1, $summary['pending']);
    }

    public function testSyncRespectsTheLimit(): void
    {
        $calls = 0;
        $this->client->method('requestApi')->willReturnCallback(function () use (&$calls): ?array {
            $calls++;

            return ['status' => 'winning', 'current_price' => 10, 'price_to_win' => 10];
        });

        $summary = $this->service->syncCompany($this->provider, 1, null, false);

        self::assertSame(1, $calls);
        self::assertSame(1, $summary['read']);
        self::assertSame(1, $summary['pending']);
    }

    public function testReportListsLosingFirstFiltersAndNeverReadIsNoData(): void
    {
        $this->saved[1] = ['item_id' => 'MLB1', 'status' => 'competing', 'losing' => true, 'our_price' => 120.0, 'price_to_win' => 100.0, 'difference' => 20.0, 'read_at' => '2026-12-21T12:00:00+00:00'];

        $all = $this->service->report($this->provider);
        self::assertSame(['competing' => 1, 'sharing_first_place' => 0, 'winning' => 0, 'no_data' => 1, 'total' => 2], $all['summary']);
        self::assertSame(['MLB1', 'MLB2'], array_column($all['items'], 'item_id'));
        self::assertSame('no_data', $all['items'][1]['status']);
        self::assertSame('never_read', $all['items'][1]['no_data_reason']);
        self::assertSame(80.0, $all['items'][0]['minimum_price']);
        self::assertSame('Alto-falante', $all['items'][0]['product']);
        self::assertSame('2026-12-21T12:00:00+00:00', $all['last_read_at']);

        $losing = $this->service->report($this->provider, 'losing');
        self::assertSame(1, $losing['count']);
        self::assertSame('MLB1', $losing['items'][0]['item_id']);
        self::assertSame(2, $losing['summary']['total'], 'summary always counts every listing');
        self::assertSame(1, $this->service->report($this->provider, 'no_data')['count']);
        self::assertSame(2, $this->service->report($this->provider, 'all')['count']);
    }
}
