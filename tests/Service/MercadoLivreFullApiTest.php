<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreFull;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullReplenishmentService;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullSyncApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Full: stock, operations, replenishment, estimated age/cost and the manual sync with before/after (api-platform-integration#431). Mercado Livre is mocked. */
final class MercadoLivreFullApiTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivreFullApi $api;
    private People $provider;
    /** @var list<array{string, string, array}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreFullApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->logger = $logger;
        $this->api = new MercadoLivreFullApi($this->client, $logger, static fn () => new \DateTimeImmutable('2026-12-22 10:00:00', new \DateTimeZone('UTC')));
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    private $logger;

    /** @param list<array{int, mixed}> $responses status/body in call order */
    private function script(array $responses): void
    {
        $this->client->method('sendFulfillment')->willReturnCallback(function (string $m, string $p, array $q) use (&$responses): array {
            $this->calls[] = [$m, $p, $q];
            [$status, $body] = array_shift($responses) ?? [500, []];

            return ['status' => $status, 'body' => $body];
        });
    }

    private static function stockBody(): array
    {
        return ['inventory_id' => 'LCQI05831', 'total' => 20, 'available_quantity' => 5, 'not_available_quantity' => 15, 'not_available_detail' => [
            ['status' => 'damage', 'quantity' => 2, 'conditions' => [['condition' => 'arrived_damaged', 'quantity' => 1], ['condition' => 'damaged_in_full', 'quantity' => 1]]],
            ['status' => 'noFiscalCoverage', 'quantity' => 5], ['status' => 'withdrawal', 'quantity' => 8],
        ], 'external_references' => [['type' => 'item', 'id' => 'MLB1557246024', 'variation_id' => 4742223403]]];
    }

    private static function replenishment(string $user = 'MLBU123', ?string $inventory = 'LCQI05831', int $planning = 40, string $urgency = 'THIS_WEEK', int $suggest = 510): array
    {
        return ['identifiers' => ['user_product_id' => $user, 'inventory_id' => $inventory, 'seller_sku' => 'SKU-1'], 'product' => ['tags' => ['star_product', 'is_fulfillment']],
            'stock' => ['total_stock' => $planning, 'shipping_urgency' => $urgency, 'minimum_distributable_stock' => 95],
            'sales' => ['sales_totals' => ['period' => '30DAYS', 'currency' => 'BRL', 'gmv' => [['full' => 1467.5]], 'units_sold' => [['full' => 21]]],
                'sales_history' => [['start_date' => '2026-12-10', 'end_date' => '2026-12-16', 'units_sold' => 4, 'days_out_of_stock' => 5, 'campaigns' => []], ['start_date' => '2026-12-03', 'end_date' => '2026-12-09', 'units_sold' => 3, 'days_out_of_stock' => 1, 'campaigns' => ['X']]]],
            'recommendation' => ['recommendation_type' => 'REPLENISH', 'suggested_quantity' => ['type' => 'exact', 'value' => $suggest], 'replenishment_deadline' => 'THIS_WEEK', 'replenishment_frequency' => 4],
            'eligibility_benefits' => ['AGING']];
    }

    private static function op(int $id, string $date, int $delta, string $type = 'INBOUND_RECEPTION'): array
    {
        return ['id' => $id, 'seller_id' => 1, 'inventory_id' => 'LCQI05831', 'date_created' => $date, 'type' => $type, 'detail' => ['available_quantity' => $delta, 'not_available_detail' => []], 'result' => ['total' => 0, 'available_quantity' => 0, 'not_available_quantity' => 0, 'not_available_detail' => []], 'external_references' => []];
    }

    public function testStockNormalizesAndNeverCountsAsSellable(): void
    {
        $this->script([[200, self::stockBody()]]);
        $result = $this->api->getStock($this->provider, null, 'LCQI05831');

        self::assertSame(['GET', '/inventories/LCQI05831/stock/fulfillment', ['include_attributes' => 'conditions']], $this->calls[0]);
        $stock = $result['stocks'][0];
        self::assertSame(20, $stock['total']);
        self::assertSame(5, $stock['available']);
        self::assertSame(15, $stock['not_available']);
        self::assertSame('damaged', $stock['not_available_detail'][0]['status']);
        self::assertSame('no_fiscal_coverage', $stock['not_available_detail'][1]['status']);
        self::assertSame('arrived_damaged', $stock['not_available_detail'][0]['conditions'][0]['condition']);
        self::assertFalse($stock['sellable_for_erp']);
        self::assertSame('MLB1557246024', $stock['references'][0]['item_id']);
        self::assertSame(5, $result['summary']['available']);
    }

    public function testStockOfItemUsesInventoryOfEachVariation(): void
    {
        $this->client->method('getItem')->willReturn(['id' => 'MLB1557246024', 'variations' => [['inventory_id' => 'AAAA1111'], ['inventory_id' => 'BBBB2222'], ['id' => 3]]]);
        $this->script([[200, ['inventory_id' => 'AAAA1111', 'available_quantity' => 1, 'not_available_quantity' => 0]], [200, ['inventory_id' => 'BBBB2222', 'available_quantity' => 2, 'not_available_quantity' => 1]]]);
        $result = $this->api->getStock($this->provider, 'MLB1557246024', null, false);

        self::assertSame(['/inventories/AAAA1111/stock/fulfillment', '/inventories/BBBB2222/stock/fulfillment'], array_column($this->calls, 1));
        self::assertSame([], $this->calls[0][2]);
        self::assertSame(4, $result['summary']['total']);
        self::assertSame(3, $result['summary']['available']);
    }

    public function testItemWithoutInventoryIsNotInFull(): void
    {
        $this->client->method('getItem')->willReturn(['id' => 'MLB1557246024']);
        $this->client->expects(self::never())->method('sendFulfillment');
        $result = $this->api->getStock($this->provider, 'MLB1557246024');

        self::assertTrue($result['success']);
        self::assertFalse($result['in_full']);
    }

    public function testInvalidIdsAreRefusedWithoutCalling(): void
    {
        $this->client->expects(self::never())->method('sendFulfillment');
        self::assertSame('invalid_inventory_id', $this->api->getStock($this->provider, null, 'a/../b')['error']);
        self::assertSame('invalid_inventory_id', $this->api->getStock($this->provider)['error']);
        self::assertSame('invalid_item_id', $this->api->getStock($this->provider, '../x')['error']);
        self::assertSame('invalid_user_product_id', $this->api->getReplenishment($this->provider, 'MLB123')['error']);
        self::assertSame('invalid_country', $this->api->getReplenishment($this->provider, 'MLBU123', 'br')['error']);
        self::assertSame('invalid_operation_id', $this->api->getOperation($this->provider, '12x')['error']);
        self::assertSame('seller_not_configured', $this->api->listOperations($this->provider, '', 'LCQI05831')['error']);
    }

    public function testForbiddenErrorIsSanitizedWithoutToken(): void
    {
        $this->script([[403, ['status' => 403, 'error' => 'forbidden', 'message' => 'User 281349747 cannot access to seller_product ESZJ28231 Bearer APP_USR-123-abc', 'cause' => []]]]);
        $result = $this->api->getStock($this->provider, null, 'ESZJ28231');

        self::assertFalse($result['success']);
        self::assertSame(403, $result['http_status']);
        self::assertStringNotContainsString('APP_USR-123', json_encode($result));
    }

    public function testOperationsQueryAndWindowRules(): void
    {
        $this->script([[200, ['paging' => ['total' => 2, 'scroll' => 'abc=='], 'results' => [self::op(1, '2026-12-20T10:00:00Z', 10), self::op(2, '2026-12-21T10:00:00Z', -2, 'SALE_CONFIRMATION')]]]]);
        $result = $this->api->listOperations($this->provider, '384324657', 'LCQI05831', '2026-12-01', '2026-12-22', 'sale_confirmation', 50, 'abc==');

        self::assertSame(['seller_id' => '384324657', 'inventory_id' => 'LCQI05831', 'date_from' => '2026-12-01', 'date_to' => '2026-12-22', 'limit' => 50, 'type' => 'SALE_CONFIRMATION', 'scroll' => 'abc=='], $this->calls[0][2]);
        self::assertSame('inbound_reception', $result['operations'][0]['type']);
        self::assertSame(-2, $result['operations'][1]['available_delta']);
        self::assertSame('abc==', $result['paging']['scroll']);

        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->client->expects(self::never())->method('sendFulfillment');
        $api = new MercadoLivreFullApi($this->client, null, static fn () => new \DateTimeImmutable('2026-12-22 10:00:00'));
        self::assertSame('period_too_long', $api->listOperations($this->provider, '1', 'LCQI05831', '2026-09-01', '2026-12-01')['error']);
        self::assertSame('period_too_old', $api->listOperations($this->provider, '1', 'LCQI05831', '2025-10-01', '2025-10-20')['error']);
        self::assertSame('invalid_dates', $api->listOperations($this->provider, '1', 'LCQI05831', '2026-12-10', '2026-12-10')['error']);
        self::assertSame('invalid_dates', $api->listOperations($this->provider, '1', 'LCQI05831', '2026-12-10', '2027-01-10')['error']);
        self::assertSame('invalid_type', $api->listOperations($this->provider, '1', 'LCQI05831', null, null, 'x;y')['error']);
        self::assertSame('invalid_scroll', $api->listOperations($this->provider, '1', 'LCQI05831', null, null, null, 10, 'a b')['error']);
    }

    public function testWindowDoesNotDependOnTheProcessTimezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');
        try {
            $window = MercadoLivreFull::operationWindow('2026-12-01', '2026-12-22', new \DateTimeImmutable('2026-12-22 10:00:00', new \DateTimeZone('UTC')));
            self::assertTrue($window['ok']);
            self::assertSame('2026-12-22', $window['date_to']);
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testDefaultOperationWindowIsFifteenDays(): void
    {
        $this->script([[200, ['paging' => ['total' => 0, 'scroll' => ''], 'results' => []]]]);
        $result = $this->api->listOperations($this->provider, '1', 'LCQI05831');

        self::assertSame(['date_from' => '2026-12-07', 'date_to' => '2026-12-22'], $result['period']);
        self::assertNull($result['paging']['scroll']);
    }

    public function testReplenishmentNormalizesPlanningAndAging(): void
    {
        $this->script([[200, self::replenishment()]]);
        $result = $this->api->getReplenishment($this->provider, 'MLBU123');
        $r = $result['replenishment'];

        self::assertSame(['GET', '/marketplace/fbm/user-products/MLBU123/replenishment', ['country' => 'BR']], $this->calls[0]);
        self::assertSame(510, $r['recommendation']['suggested_quantity']);
        self::assertSame('THIS_WEEK', $r['stock']['shipping_urgency']);
        self::assertTrue($r['aging_benefit_eligible']);
        self::assertSame(6, $r['sales']['days_out_of_stock']);
        self::assertSame(21, $r['sales']['units_sold']);
        self::assertFalse($result['partial']);
    }

    public function testSellerReplenishmentFiltersAndPartialContent(): void
    {
        $this->script([[206, ['seller_id' => 1, 'results' => [self::replenishment()], 'warnings' => [['user_product_id' => 'MLBU123', 'code' => 'partial_content', 'content_missing' => ['sales']]], 'paging' => ['limit' => 5, 'offset' => 10, 'total' => 134]]]]);
        $result = $this->api->listReplenishment($this->provider, '1', 'BR', 'urgent,this_week', 'star_products', 99, 10);

        self::assertSame(['country' => 'BR', 'limit' => 20, 'offset' => 10, 'shipping_urgency' => 'URGENT,THIS_WEEK', 'product_tags' => 'STAR_PRODUCTS'], $this->calls[0][2]);
        self::assertTrue($result['partial']);
        self::assertSame('partial_content', $result['warnings'][0]['code']);
        self::assertSame(134, $result['paging']['total']);

        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->client->expects(self::never())->method('sendFulfillment');
        $api = new MercadoLivreFullApi($this->client);
        self::assertSame('invalid_urgency', $api->listReplenishment($this->provider, '1', 'BR', 'SOON')['error']);
        self::assertSame('invalid_product_tags', $api->listReplenishment($this->provider, '1', 'BR', null, 'ALL')['error']);
    }

    public function testReportCombinesPlanningAndStockWithPendingEstimate(): void
    {
        $this->script([
            [200, ['seller_id' => 1, 'results' => [self::replenishment('MLBU1', 'LCQI05831', 40), self::replenishment('MLBU2', null, 0, 'NO_URGENCY', 0)], 'warnings' => [], 'paging' => ['limit' => 20, 'offset' => 0, 'total' => 2]]],
            [200, self::stockBody()],
        ]);
        $report = $this->api->report($this->provider, '1');

        self::assertSame('/inventories/LCQI05831/stock/fulfillment', $this->calls[1][1]);
        self::assertCount(2, $this->calls, 'a product outside Full is not read in the stock endpoint');
        self::assertSame(20, $report['products'][0]['full_stock']['total']);
        self::assertSame(20, $report['products'][0]['pending_inbound_estimate']); // 40 planned - 20 held
        self::assertNull($report['products'][1]['pending_inbound_estimate']);
        self::assertSame(['products' => 2, 'in_full' => 1, 'available' => 5, 'not_available' => 15, 'pending_inbound_estimate' => 20, 'suggested_quantity' => 510, 'urgent' => 1, 'aging_benefit_eligible' => 2, 'stock_errors' => 0], $report['summary']);
    }

    public function testEstimateAgeIsFifoAndReconciledWithCurrentStock(): void
    {
        $now = new \DateTimeImmutable('2026-12-22');
        $ops = array_map(MercadoLivreFull::normalizeOperation(...), [
            self::op(1, '2026-01-10T10:00:00Z', 100),            // 346 days
            self::op(2, '2026-06-01T10:00:00Z', 50),             // 204 days
            self::op(3, '2026-12-01T10:00:00Z', 30),             // 21 days
            self::op(4, '2026-12-02T10:00:00Z', -120, 'SALE_CONFIRMATION'), // eats 100 + 20 of the 2nd layer
        ]);
        $age = MercadoLivreFull::estimateAge($ops, 60, $now);

        self::assertTrue($age['estimated']);
        self::assertSame(30, $age['bands']['181-270']);
        self::assertSame(30, $age['bands']['0-30']);
        self::assertSame(0, $age['bands']['366+']);
        self::assertSame(203, $age['oldest_known_days']);
        self::assertSame(60, array_sum($age['bands']));

        // the ERP holds less than the operations explain: the oldest units are dropped; more: the rest is "older than the window"
        $less = MercadoLivreFull::estimateAge($ops, 40, $now);
        self::assertSame(10, $less['bands']['181-270']);
        self::assertSame(20, $less['units_reconciled']);
        $more = MercadoLivreFull::estimateAge($ops, 75, $now);
        self::assertSame(15, $more['bands']['366+']);
        self::assertSame(15, $more['units_older_than_window']);
    }

    public function testStockAgeReadsTheWindowsAndEstimatesCostOnlyWithRates(): void
    {
        $now = '2026-12-22';
        $responses = [[200, ['inventory_id' => 'LCQI05831', 'available_quantity' => 30, 'not_available_quantity' => 0]]];
        $responses[] = [200, ['paging' => ['total' => 2, 'scroll' => 'S1'], 'results' => [self::op(3, '2026-12-01T10:00:00Z', 30)]]];
        $responses[] = [200, ['paging' => ['total' => 2, 'scroll' => null], 'results' => [self::op(2, '2026-11-20T10:00:00Z', 0)]]];
        for ($i = 2; $i < 8; $i++) {
            $responses[] = [200, ['paging' => ['total' => 0, 'scroll' => ''], 'results' => []]];
        }
        $this->script($responses);
        $result = $this->api->stockAge($this->provider, '384324657', 'LCQI05831', '0-30=0.5,91-180=2');

        self::assertSame('/inventories/LCQI05831/stock/fulfillment', $this->calls[0][1]);
        self::assertSame('S1', $this->calls[2][2]['scroll']);
        self::assertSame(['date_from' => '2026-10-23', 'date_to' => $now, 'limit' => 1000], array_intersect_key($this->calls[1][2], ['date_from' => 1, 'date_to' => 1, 'limit' => 1]));
        self::assertCount(9, $this->calls, 'stock + 2 pages of the first window + 6 more windows (7 x 60 days cover 12 months)');
        self::assertSame(30, $result['age']['bands']['0-30']);
        self::assertSame(15.0, $result['storage_cost']['total']);
        self::assertSame(['units' => 30, 'rate' => 0.5, 'cost' => 15.0], $result['storage_cost']['by_band']['0-30']);
        self::assertSame(2, $result['operations_read']);
    }

    public function testCostIsNullWithoutRatesAndRatesAreValidated(): void
    {
        $cost = MercadoLivreFull::storageCost(['0-30' => 10], []);
        self::assertNull($cost['total']);
        self::assertNull(MercadoLivreFull::parseRates('999-1000=2'));
        self::assertNull(MercadoLivreFull::parseRates('0-30=-1'));
        self::assertNull(MercadoLivreFull::parseRates('0-30=5000'));
        self::assertSame(['0-30' => 1.5], MercadoLivreFull::parseRates(['0-30' => '1.5']));

        $this->client->expects(self::never())->method('sendFulfillment');
        self::assertSame('invalid_rates', $this->api->stockAge($this->provider, '1', 'LCQI05831', 'abc')['error']);
    }

    public function testBandsAndPendingEstimate(): void
    {
        self::assertSame('0-30', MercadoLivreFull::bandFor(0));
        self::assertSame('31-60', MercadoLivreFull::bandFor(31));
        self::assertSame('271-365', MercadoLivreFull::bandFor(365));
        self::assertSame('366+', MercadoLivreFull::bandFor(366));
        self::assertNull(MercadoLivreFull::pendingInboundEstimate(null, 3));
        self::assertSame(0, MercadoLivreFull::pendingInboundEstimate(2, 3));
    }

    public function testManualSyncAnswersBeforeAfterAndLogs(): void
    {
        $service = $this->createMock(MercadoLivreFullReplenishmentService::class);
        $service->method('snapshot')->willReturnOnConsecutiveCalls(
            [10 => ['restock_suggestion' => 5, 'external_stock' => 3.0], 11 => ['restock_suggestion' => 1, 'external_stock' => 1.0]],
            [10 => ['restock_suggestion' => 9, 'external_stock' => 3.0], 11 => ['restock_suggestion' => 1, 'external_stock' => 1.0], 12 => ['restock_suggestion' => 2, 'external_stock' => 0.0]]
        );
        $service->expects(self::once())->method('sync')->with($this->provider, 'BR')->willReturn(['success' => true, 'results' => 3, 'stored' => 3, 'unmatched' => 0, 'pages' => 1]);
        $sync = new MercadoLivreFullSyncApi($service, $this->logger);
        $result = $sync->sync($this->provider);

        self::assertTrue($result['success']);
        self::assertTrue($result['changed']);
        self::assertSame(['rows' => 2], $result['before']);
        self::assertSame(['rows' => 3, 'changed_rows' => 2], $result['after']);
        self::assertSame(5, $result['changes'][0]['before']['restock_suggestion']);
        self::assertSame(9, $result['changes'][0]['after']['restock_suggestion']);
        self::assertNull($result['changes'][1]['before']);
        if ($this->logger !== null) {
            $log = null;
            foreach ($this->logs as [$m, $c]) {
                if (str_contains($m, 'full sync changed')) {
                    $log = $c;
                }
            }
            self::assertNotNull($log);
            self::assertSame(7, $log['company_id']);
            self::assertSame(['rows' => 2], $log['before']);
            self::assertSame(2, $log['after']['changed_rows']);
            self::assertStringNotContainsStringIgnoringCase('token', json_encode($log));
        }
    }

    public function testManualSyncFailureAndNoChange(): void
    {
        $service = $this->createMock(MercadoLivreFullReplenishmentService::class);
        $service->method('snapshot')->willReturn([]);
        $service->method('sync')->willReturnOnConsecutiveCalls(['success' => false, 'error' => 'not_connected'], ['success' => true, 'results' => 0, 'stored' => 0, 'unmatched' => 0, 'pages' => 1]);
        $sync = new MercadoLivreFullSyncApi($service, $this->logger);

        $failed = $sync->sync($this->provider);
        self::assertFalse($failed['success']);
        self::assertFalse($failed['changed']);
        self::assertSame('not_connected', $failed['error']);

        $same = $sync->sync($this->provider);
        self::assertTrue($same['success']);
        self::assertFalse($same['changed']);
        self::assertSame('invalid_country', $sync->sync($this->provider, 'br')['error']);
    }
}
