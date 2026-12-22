<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotions;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotionsApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Seller promotions: reads, join/leave with before/after, manual campaign (api-platform-integration#429). Mercado Livre is mocked. */
final class MercadoLivrePromotionsApiTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivrePromotionsApi $api;
    private People $provider;
    /** @var list<array{string, string, array, ?array}> */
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
                public function __construct(private MercadoLivrePromotionsApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivrePromotionsApi($this->client, $logger, static fn () => new \DateTimeImmutable('2026-12-22 10:00:00'));
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** @param list<array{int, mixed}> $responses status/body in call order */
    private function script(array $responses): void
    {
        $this->client->method('sendSellerPromotions')->willReturnCallback(function (string $m, string $p, array $q, ?array $j) use (&$responses): array {
            $this->calls[] = [$m, $p, $q, $j];
            [$status, $body] = array_shift($responses) ?? [500, []];

            return ['status' => $status, 'body' => $body];
        });
    }

    private static function deal(string $status = 'candidate'): array
    {
        return ['id' => 'P-MLB1', 'type' => 'DEAL', 'status' => $status, 'name' => 'Black', 'price' => 0, 'original_price' => 100, 'min_discounted_price' => 50, 'max_discounted_price' => 90, 'suggested_discounted_price' => 85];
    }

    public function testNormalizeItemPromotionExposesReferenceAndCredibility(): void
    {
        $row = MercadoLivrePromotions::normalizeItemPromotion(self::deal());
        self::assertTrue($row['can_join']);
        self::assertSame(100.0, $row['price_credibility']['reference_price']);
        self::assertSame(90.0, $row['price_credibility']['max_credible_price']);
        self::assertSame(10.0, $row['price_credibility']['min_discount_percent']);
        self::assertSame(50.0, $row['price_credibility']['max_discount_percent']);
        self::assertFalse(MercadoLivrePromotions::normalizeItemPromotion(self::deal('started'))['can_join']);
    }

    public function testListPromotionsUsesSellerEndpointAndSummarizes(): void
    {
        $this->script([[200, ['results' => [['id' => 'P-MLB1', 'type' => 'DEAL', 'status' => 'started', 'name' => 'A'], ['id' => 'C-MLB2', 'type' => 'SELLER_CAMPAIGN', 'status' => 'pending']], 'paging' => ['total' => 2]]]]);
        $result = $this->api->listPromotions($this->provider, '123');

        self::assertSame(['GET', '/seller-promotions/users/123', [], null], $this->calls[0]);
        self::assertSame(2, $result['summary']['total']);
        self::assertSame(1, $result['summary']['DEAL:started']);
        self::assertFalse($this->api->listPromotions($this->provider, '')['success']);
    }

    public function testGetPromotionReturnsEligibleItems(): void
    {
        $this->script([[200, ['id' => 'P-MLB1', 'type' => 'DEAL', 'status' => 'started']], [200, ['results' => [self::deal(), self::deal('started')], 'paging' => ['limit' => 50]]]]);
        $result = $this->api->getPromotion($this->provider, 'P-MLB1', 'deal', true, 'candidate', 'mlb9', 500);

        self::assertSame(['promotion_type' => 'DEAL', 'limit' => 50, 'status' => 'candidate', 'item_id' => 'MLB9'], $this->calls[1][2]);
        self::assertSame('/seller-promotions/promotions/P-MLB1/items', $this->calls[1][1]);
        self::assertSame(1, $result['eligible_count']);
        self::assertSame('invalid_promotion_type', $this->api->getPromotion($this->provider, 'P-MLB1', 'NOPE')['error']);
    }

    public function testJoinDealSendsOnlyAfterValidationAndReturnsBeforeAfter(): void
    {
        $this->script([[200, [self::deal()]], [200, ['price' => 80, 'original_price' => 100]], [200, [self::deal('started')]]]);
        $result = $this->api->join($this->provider, 'mlb1', ['promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 80]);

        self::assertTrue($result['success']);
        self::assertSame(['POST', '/seller-promotions/items/MLB1', [], ['promotion_id' => 'P-MLB1', 'promotion_type' => 'DEAL', 'deal_price' => 80.0]], $this->calls[1]);
        self::assertSame('candidate', $result['before'][0]['status']);
        self::assertSame('started', $result['after'][0]['status']);
        self::assertSame(20.0, $result['discount_percent']);
        if ($this->logs !== []) {
            $log = end($this->logs);
            self::assertSame('Mercado Livre promotion join changed', $log[0]);
            self::assertArrayHasKey('before', $log[1]);
            self::assertArrayHasKey('after', $log[1]);
            self::assertStringNotContainsString('Bearer', json_encode($log[1]));
        }
    }

    #[DataProvider('refusedJoins')]
    public function testJoinRefusesWithoutCallingMercadoLivreToWrite(array $input, array $entries, string $error): void
    {
        $this->script([[200, $entries]]);
        $result = $this->api->join($this->provider, 'MLB1', $input);

        self::assertFalse($result['success']);
        self::assertFalse($result['changed']);
        self::assertSame($error, $result['error']);
        self::assertCount(1, $this->calls, 'only the read happened');
    }

    public static function refusedJoins(): array
    {
        $d = ['promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 80];
        return [
            'unsupported type' => [['promotion_type' => 'SMART', 'deal_price' => 80], [], 'unsupported_promotion_type'],
            'price above credible' => [['deal_price' => 95] + $d, [self::deal()], 'price_not_credible'],
            'price below minimum' => [['deal_price' => 40] + $d, [self::deal()], 'price_below_minimum'],
            'not a discount' => [['deal_price' => 100] + $d, [self::deal()], 'price_not_a_discount'],
            'discount under 5%' => [['deal_price' => 97] + $d, [['max_discounted_price' => null] + self::deal()], 'discount_out_of_range'],
            'not invited' => [['promotion_id' => 'P-MLB9'] + $d, [self::deal()], 'not_in_promotion'],
            'already started' => [$d, [self::deal('started')], 'not_candidate'],
            'bad price' => [['deal_price' => -1] + $d, [self::deal()], 'invalid_deal_price'],
            'top above price' => [['top_deal_price' => 90] + $d, [self::deal()], 'invalid_top_deal_price'],
        ];
    }

    public function testIndividualDiscountValidatesDatesAndPeriod(): void
    {
        $base = ['promotion_type' => 'PRICE_DISCOUNT', 'deal_price' => 80];
        $entries = [['type' => 'PRICE_DISCOUNT', 'status' => 'candidate', 'original_price' => 100]];
        foreach ([
            [['start_date' => '2026-12-21T00:00:00', 'finish_date' => '2026-12-23T00:00:00'], 'invalid_dates'],
            [['start_date' => '2026-12-23', 'finish_date' => '2026-12-24'], 'invalid_dates'],
            [['start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-22T00:00:00'], 'invalid_dates'],
            [['start_date' => '2026-12-23T00:00:00', 'finish_date' => '2027-01-20T00:00:00'], 'period_too_long'],
        ] as [$dates, $error]) {
            $this->calls = [];
            $client = $this->createMock(MercadoLivreClient::class);
            $client->method('sendSellerPromotions')->willReturn(['status' => 200, 'body' => $entries]);
            $api = new MercadoLivrePromotionsApi($client, null, static fn () => new \DateTimeImmutable('2026-12-22 10:00:00'));
            self::assertSame($error, $api->join($this->provider, 'MLB1', $base + $dates)['error'], $error);
        }

        $this->script([[200, $entries], [200, ['price' => 80, 'original_price' => 100]], [200, [['type' => 'PRICE_DISCOUNT', 'status' => 'pending', 'price' => 80, 'original_price' => 100]]]]);
        $ok = $this->api->join($this->provider, 'MLB1', $base + ['start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-30T00:00:00']);
        self::assertTrue($ok['success']);
        self::assertSame('PRICE_DISCOUNT', $this->calls[1][3]['promotion_type']);
        self::assertSame('2026-12-30T00:00:00', $this->calls[1][3]['finish_date']);
    }

    public function testIndividualDiscountRefusedWhenOneIsAlreadyRunning(): void
    {
        $this->script([[200, [['type' => 'PRICE_DISCOUNT', 'status' => 'started', 'price' => 80, 'original_price' => 100]]]]);
        $result = $this->api->join($this->provider, 'MLB1', ['promotion_type' => 'PRICE_DISCOUNT', 'deal_price' => 70, 'start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-24T00:00:00']);
        self::assertSame('already_has_discount', $result['error']);
    }

    public function testJoinMercadoLivreErrorIsSanitizedAndReportsNotChanged(): void
    {
        $this->script([[200, [self::deal()]], [400, ['message' => 'Errors: ERROR_CREDIBILITY_DISCOUNTED_PRICE', 'error' => 'bad_request', 'cause' => [['code' => 'ERROR_CREDIBILITY_DISCOUNTED_PRICE', 'message' => 'The discounted price is not credible.']], 'access_token' => 'SECRET']]]);
        $result = $this->api->join($this->provider, 'MLB1', ['promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1', 'deal_price' => 80]);

        self::assertSame('mercadolivre_error', $result['error']);
        self::assertSame(400, $result['http_status']);
        self::assertFalse($result['changed']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testLeaveSendsDeleteWithTypeAndIdAndReadsAfter(): void
    {
        $this->script([[200, [self::deal('started')]], [200, []], [200, [self::deal()]]]);
        $result = $this->api->leave($this->provider, 'MLB1', 'DEAL', 'P-MLB1');

        self::assertTrue($result['success']);
        self::assertSame(['DELETE', '/seller-promotions/items/MLB1', ['promotion_type' => 'DEAL', 'promotion_id' => 'P-MLB1'], null], $this->calls[1]);
        self::assertSame('started', $result['before'][0]['status']);
        self::assertSame('candidate', $result['after'][0]['status']);
    }

    public function testLeaveRefusesWhenItemIsNotInThePromotionOrTypeUnsupported(): void
    {
        $this->script([[200, [self::deal()]], [200, [self::deal()]], [200, []]]);
        self::assertSame('not_in_promotion', $this->api->leave($this->provider, 'MLB1', 'SELLER_CAMPAIGN', 'C-MLB1')['error']);
        self::assertSame('invalid_promotion_id', $this->api->leave($this->provider, 'MLB1', 'DEAL', null)['error']);
        self::assertSame('unsupported_promotion_type', $this->api->leave($this->provider, 'MLB1', 'DOD', 'P-MLB1')['error']);
        self::assertCount(3, $this->calls);
        self::assertSame(['GET', 'GET', 'GET'], array_column($this->calls, 0));
    }

    public function testCreateCampaignValidatesChecksDuplicateAndReadsAfter(): void
    {
        $this->script([
            [200, ['results' => [['id' => 'C-MLB1', 'type' => 'SELLER_CAMPAIGN', 'name' => 'Natal']]]],
            [200, ['results' => []]],
            [201, ['id' => 'C-MLB360923', 'type' => 'SELLER_CAMPAIGN', 'sub_type' => 'FLEXIBLE_PERCENTAGE', 'status' => 'pending', 'name' => 'Ano Novo']],
            [200, ['id' => 'C-MLB360923', 'type' => 'SELLER_CAMPAIGN', 'status' => 'pending', 'name' => 'Ano Novo']],
        ]);
        $dup = $this->api->createCampaign($this->provider, '123', 'natal', '2026-12-23T00:00:00', '2026-12-26T00:00:00');
        self::assertSame('duplicate_name', $dup['error']);
        self::assertCount(1, $this->calls);

        $ok = $this->api->createCampaign($this->provider, '123', 'Ano Novo', '2026-12-23T00:00:00', '2026-12-26T00:00:00');
        self::assertTrue($ok['success']);
        self::assertSame(['POST', '/seller-promotions/promotions', [], ['promotion_type' => 'SELLER_CAMPAIGN', 'name' => 'Ano Novo', 'sub_type' => 'FLEXIBLE_PERCENTAGE', 'start_date' => '2026-12-23T00:00:00', 'finish_date' => '2026-12-26T00:00:00']], $this->calls[2]);
        self::assertSame('C-MLB360923', $ok['campaign']['id']);
        self::assertSame('pending', $ok['after']['status']);
    }

    public function testCreateCampaignRejectsBadInputBeforeAnyCall(): void
    {
        $this->script([]);
        self::assertSame('invalid_name', $this->api->createCampaign($this->provider, '123', '  ', '2026-12-23T00:00:00', '2026-12-24T00:00:00')['error']);
        self::assertSame('invalid_dates', $this->api->createCampaign($this->provider, '123', 'X', '2026-12-01T00:00:00', '2026-12-24T00:00:00')['error']);
        self::assertSame('period_too_long', $this->api->createCampaign($this->provider, '123', 'X', '2026-12-23T00:00:00', '2027-02-24T00:00:00')['error']);
        self::assertSame([], $this->calls);
    }

    public function testItemPromotionsFallsBackToItemPriceWhenListingHasNoPromotion(): void
    {
        $this->script([[200, []]]);
        $this->client->method('requestApi')->willReturn(['id' => 'MLB1', 'price' => 100]);
        $result = $this->api->getItemPromotions($this->provider, 'MLB1');
        self::assertTrue($result['success']);
        self::assertSame(0, $result['summary']['total']);
        self::assertSame('invalid_item_id', $this->api->getItemPromotions($this->provider, 'x')['error']);
    }
}
