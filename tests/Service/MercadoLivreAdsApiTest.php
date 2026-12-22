<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreAds;
use ControleOnline\Service\MercadoLivre\MercadoLivreAdsApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Product Ads: advertiser, campaigns, ads, spend/ROAS, pause/activate and budget with before/after (api-platform-integration#430). Mercado Livre is mocked. */
final class MercadoLivreAdsApiTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivreAdsApi $api;
    private People $provider;
    /** @var list<array{string, string, array, ?array, string}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        // psr/log is not installed in the framework-free CI job: the log assertions only run when it is.
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreAdsApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivreAdsApi($this->client, $logger, static fn () => new \DateTimeImmutable('2026-12-22 10:00:00'));
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** @param list<array{int, mixed}> $responses status/body in call order */
    private function script(array $responses): void
    {
        $this->client->method('sendAdvertising')->willReturnCallback(function (string $m, string $p, array $q, ?array $j, string $v) use (&$responses): array {
            $this->calls[] = [$m, $p, $q, $j, $v];
            [$status, $body] = array_shift($responses) ?? [500, []];

            return ['status' => $status, 'body' => $body];
        });
    }

    private static function advertisers(): array
    {
        return ['advertisers' => [['advertiser_id' => 55, 'site_id' => 'MLM', 'advertiser_name' => 'X'], ['advertiser_id' => 882927, 'site_id' => 'MLB', 'advertiser_name' => 'Loja', 'account_name' => 'MLB - Loja']]];
    }

    private static function campaign(string $status = 'active', float $budget = 50.0): array
    {
        return ['id' => 355189450, 'name' => 'Principal', 'status' => $status, 'strategy' => 'PROFITABILITY', 'budget' => $budget, 'roas_target' => 4.0, 'channel' => 'marketplace', 'currency_id' => 'BRL'];
    }

    private function logged(string $needle): ?array
    {
        foreach ($this->logs as [$message, $context]) {
            if (str_contains($message, $needle)) {
                return $context;
            }
        }

        return null;
    }

    public function testListAdvertisersUsesApiVersion1AndNormalizes(): void
    {
        $this->script([[200, self::advertisers()]]);
        $result = $this->api->listAdvertisers($this->provider);

        self::assertSame(['GET', '/advertising/advertisers', ['product_id' => 'PADS'], null, '1'], $this->calls[0]);
        self::assertSame(2, $result['total']);
        self::assertSame('882927', $result['advertisers'][1]['advertiser_id']);
    }

    public function testNoPermissionErrorIsSanitized(): void
    {
        $this->script([[404, ['message' => 'No permissions found for user_id 1', 'error' => 'not_found', 'access_token' => 'SECRET']]]);
        $result = $this->api->listAdvertisers($this->provider);

        self::assertFalse($result['success']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testListCampaignsPicksMlbAdvertiserAndReturnsSpendAndRoas(): void
    {
        $row = self::campaign() + ['metrics' => ['clicks' => 10, 'prints' => 1000, 'cost' => 20.0, 'total_amount' => 100.0]];
        $this->script([[200, self::advertisers()], [200, ['results' => [$row, self::campaign('paused')], 'paging' => ['total' => 2], 'metrics_summary' => ['cost' => 20.0, 'total_amount' => 100.0]]]]);
        $result = $this->api->listCampaigns($this->provider, null, 'ACTIVE', '2026-12-01', '2026-12-20', 'clicks,cost,roas', 50, 0, true);

        [$m, $path, $query, , $version] = $this->calls[1];
        self::assertSame('/advertising/MLB/advertisers/882927/product_ads/campaigns/search', $path);
        self::assertSame('2', $version);
        self::assertSame('active', $query['filters[status]']);
        self::assertSame('clicks,cost,roas', $query['metrics']);
        self::assertSame('2026-12-01', $query['date_from']);
        self::assertSame('true', $query['metrics_summary']);
        self::assertSame(5.0, $result['campaigns'][0]['metrics']['roas']);
        self::assertSame(20, (int) $result['campaigns'][0]['metrics']['spend']);
        self::assertSame(5.0, $result['metrics_summary']['roas']);
        self::assertSame(1, $result['summary']['status:paused']);
    }

    public function testDefaultWindowIsLast30DaysAndOldPeriodIsRefused(): void
    {
        $this->script([[200, self::advertisers()], [200, ['results' => []]]]);
        $this->api->listCampaigns($this->provider);
        self::assertSame('2026-11-23', $this->calls[1][2]['date_from']);
        self::assertSame('2026-12-22', $this->calls[1][2]['date_to']);

    }

    public function testOldPeriodAndUnknownMetricAreRefusedWithoutSending(): void
    {
        $this->script([]);
        self::assertSame('period_too_old', $this->api->listCampaigns($this->provider, null, null, '2026-01-01', '2026-12-01')['error']);
        self::assertSame('invalid_metrics', $this->api->listCampaigns($this->provider, null, null, null, null, 'clicks,drop_table')['error']);
        self::assertSame('invalid_dates', $this->api->listCampaigns($this->provider, null, null, '2026-12-25', '2026-12-26')['error']);
        self::assertSame([], $this->calls, 'nothing was sent');
    }

    public function testGetCampaignAndAdsOfCampaign(): void
    {
        $this->script([
            [200, self::advertisers()], [200, self::campaign() + ['metrics' => ['cost' => 10.0, 'total_amount' => 40.0]]],
            [200, self::advertisers()], [200, ['results' => [['id' => 9, 'ad_group_external_id' => 'MLB123', 'status' => 'ACTIVE', 'campaign_id' => 355189450, 'ad_group_type' => 'ITEM', 'metrics' => ['cost' => 3.0, 'total_amount' => 9.0]]], 'paging' => ['total' => 1]]],
        ]);
        $campaign = $this->api->getCampaign($this->provider, '355189450', null, '2026-12-01', '2026-12-10');
        self::assertSame('/advertising/MLB/product_ads/campaigns/355189450', $this->calls[1][1]);
        self::assertSame(4.0, $campaign['campaign']['metrics']['roas']);
        self::assertSame(25.0, $campaign['campaign']['metrics']['acos']);

        $ads = $this->api->listCampaignAds($this->provider, '355189450');
        self::assertSame('/advertising/MLB/advertisers/882927/product_ads/ad_groups/search', $this->calls[3][1]);
        self::assertSame('355189450', $this->calls[3][2]['filters[campaigns]']);
        self::assertSame('MLB123', $ads['ads'][0]['item_id']);
        self::assertSame(3.0, $ads['ads'][0]['metrics']['roas']);
        self::assertSame('invalid_campaign_id', $this->api->getCampaign($this->provider, '12; DROP')['error']);
    }

    public function testPauseReadsBeforeSendsOnlyStatusReadsAfterAndLogs(): void
    {
        $this->script([[200, self::advertisers()], [200, self::campaign('active')], [200, self::campaign('paused')], [200, self::campaign('paused')]]);
        $result = $this->api->updateCampaign($this->provider, '355189450', ['status' => 'paused', 'provider_id' => 7]);

        self::assertSame(['PUT', '/marketplace/advertising/MLB/product_ads/campaigns/355189450', [], ['status' => 'paused'], '2'], $this->calls[2]);
        self::assertTrue($result['changed']);
        self::assertSame('active', $result['before']['status']);
        self::assertSame('paused', $result['after']['status']);
        if ($this->logs !== []) {
            $log = $this->logged('update_campaign changed');
            self::assertSame('active', $log['before']['status']);
            self::assertSame(['status' => 'paused'], $log['request']);
            self::assertSame('paused', $log['after']['status']);
            self::assertStringNotContainsString('Bearer', json_encode($this->logs));
        }
    }

    public function testBudgetChangeSendsOnlyBudget(): void
    {
        $this->script([[200, self::advertisers()], [200, self::campaign('active', 50.0)], [200, self::campaign('active', 80.0)], [200, self::campaign('active', 80.0)]]);
        $result = $this->api->updateCampaign($this->provider, '355189450', ['status' => 'active', 'budget' => '80']);

        self::assertSame(['budget' => 80.0], $this->calls[2][3]);
        self::assertSame(50.0, $result['before']['budget']);
        self::assertSame(80.0, $result['after']['budget']);
    }

    public function testUnchangedRequestSendsNothing(): void
    {
        $this->script([[200, self::advertisers()], [200, self::campaign('active', 50.0)]]);
        $result = $this->api->updateCampaign($this->provider, '355189450', ['status' => 'active', 'budget' => 50]);

        self::assertTrue($result['success']);
        self::assertFalse($result['changed']);
        self::assertCount(2, $this->calls);
    }

    #[DataProvider('refusedUpdates')]
    public function testRefusedUpdatesNeverSend(array $input, string $error, string $current = 'active'): void
    {
        $this->script([[200, self::advertisers()], [200, self::campaign($current, 50.0)]]);
        $result = $this->api->updateCampaign($this->provider, '355189450', $input);

        self::assertFalse($result['success']);
        self::assertFalse($result['changed']);
        self::assertSame($error, $result['error']);
        self::assertCount(2, $this->calls, 'only the advertiser and the campaign were read');
        if ($this->logs !== []) {
            self::assertSame($error, $this->logged('update_campaign refused')['reason']);
        }
    }

    public static function refusedUpdates(): array
    {
        return [
            'empty' => [[], 'nothing_to_update'],
            'bad status' => [['status' => 'deleted'], 'invalid_status'],
            'zero budget' => [['budget' => 0], 'invalid_budget'],
            'negative budget' => [['budget' => -5], 'invalid_budget'],
            'text budget' => [['budget' => 'muito'], 'invalid_budget'],
            'huge budget' => [['budget' => 200000], 'invalid_budget'],
            'budget jump' => [['budget' => 300], 'budget_jump_too_large'],
            'deleted campaign' => [['status' => 'active'], 'campaign_deleted', 'deleted'],
        ];
    }

    public function testMercadoLivreErrorOnWriteIsReportedWithBeforeAndNoAfterRead(): void
    {
        $this->script([[200, self::advertisers()], [200, self::campaign('active')], [400, ['message' => 'invalid budget', 'error' => 'bad_request']]]);
        $result = $this->api->updateCampaign($this->provider, '355189450', ['status' => 'paused']);

        self::assertFalse($result['success']);
        self::assertFalse($result['changed']);
        self::assertSame('active', $result['before']['status']);
        self::assertCount(3, $this->calls);
    }

    public function testAdvertiserFromAnotherAccountIsNotFound(): void
    {
        $this->script([[200, self::advertisers()]]);
        self::assertSame('advertiser_not_found', $this->api->listCampaigns($this->provider, '999')['error']);
        self::assertSame('invalid_advertiser_id', $this->api->listCampaigns($this->provider, 'x/../y')['error']);
    }

    public function testMetricsHelperAndNormalization(): void
    {
        self::assertSame(MercadoLivreAds::DEFAULT_METRICS, MercadoLivreAds::metrics(null));
        self::assertSame(['clicks', 'cost'], MercadoLivreAds::metrics('Clicks, cost,clicks'));
        self::assertNull(MercadoLivreAds::metrics('clicks;x'));
        $m = MercadoLivreAds::normalizeMetrics(['cost' => 0.0, 'total_amount' => 0.0, 'clicks' => 3, 'junk' => 'x']);
        self::assertArrayNotHasKey('roas', $m, 'no spend, no ROAS');
        self::assertArrayNotHasKey('junk', $m);
    }
}
