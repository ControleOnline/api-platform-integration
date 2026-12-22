<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreClaims;
use ControleOnline\Service\MercadoLivre\MercadoLivreClaimsApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Claims and returns: list, detail, messages, evidences, resolutions, return and the seller writes with before/after (api-platform-integration#433). Mercado Livre is mocked. */
final class MercadoLivreClaimsApiTest extends TestCase
{
    private const SELLER = '419059118';
    private const CLAIM = '5204934310';

    private MercadoLivreClient&MockObject $client;
    private MercadoLivreClaimsApi $api;
    private People $provider;
    /** @var list<array{string, string, array, mixed}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreClaimsApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivreClaimsApi($this->client, $logger);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** Answers by "METHOD path" (first match wins, the list entry is consumed when several are given in order). @param array<string, list<array{int, mixed}>|array{int, mixed}> $routes */
    private function route(array $routes): void
    {
        $this->client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q, ?array $j) use (&$routes): array {
            $this->calls[] = [$m, $p, $q, $j];
            $key = $m . ' ' . $p;
            if (!isset($routes[$key])) {
                return ['status' => 404, 'body' => ['message' => 'no route ' . $key]];
            }
            $r = $routes[$key];
            if (isset($r[0]) && is_array($r[0]) && count($r) > 1) {
                $one = array_shift($routes[$key]);
            } elseif (isset($r[0]) && is_array($r[0])) {
                $one = $r[0];
            } else {
                $one = $r;
            }

            return ['status' => $one[0], 'body' => $one[1]];
        });
    }

    private static function claim(array $actions = [], string $status = 'opened', string $stage = 'claim', array $extra = []): array
    {
        return $extra + ['id' => 5204934310, 'resource_id' => 2000008026430162, 'status' => $status, 'type' => 'mediations', 'stage' => $stage, 'parent_id' => null, 'resource' => 'order',
            'reason_id' => 'PDD9549', 'fulfilled' => true, 'quantity_type' => 'total', 'claimed_quantity' => 1, 'site_id' => 'MLB', 'related_entities' => ['return'],
            'players' => [
                ['role' => 'complainant', 'type' => 'buyer', 'user_id' => 1325224382, 'available_actions' => []],
                ['role' => 'respondent', 'type' => 'seller', 'user_id' => 419059118, 'available_actions' => array_map(static fn (string $a): array => ['action' => $a, 'mandatory' => $a === 'send_message_to_complainant', 'due_date' => '2026-12-30T10:00:00.000-04:00'], $actions)],
            ],
            'resolution' => null, 'date_created' => '2026-12-20T08:00:00.000-04:00', 'last_updated' => '2026-12-21T08:00:00.000-04:00'];
    }

    private function path(string $suffix = ''): string
    {
        return '/post-purchase/v1/claims/' . self::CLAIM . $suffix;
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

    private function posts(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] !== 'GET'));
    }

    public function testListClaimsScopesTheSearchToTheSellerAndFlagsMandatoryActions(): void
    {
        $this->route(['GET /post-purchase/v1/claims/search' => [200, ['paging' => ['total' => 2, 'offset' => 0, 'limit' => 30], 'data' => [self::claim(['send_message_to_complainant', 'refund']), self::claim([], 'closed')]]]]);
        $r = $this->api->listClaims($this->provider, self::SELLER, 'opened', 'mediations', null, null, null, 500, 20000);

        self::assertTrue($r['success']);
        self::assertSame(2, $r['summary']['returned']);
        self::assertSame(1, $r['summary']['waiting_seller_action']);
        self::assertSame('PDD', $r['claims'][0]['reason_group']);
        self::assertSame('1325224382', $r['claims'][0]['buyer_id']);
        $q = $this->calls[0][2];
        self::assertEqualsCanonicalizing(['players.role' => 'respondent', 'players.user_id' => self::SELLER, 'status' => 'opened', 'type' => 'mediations', 'limit' => 100, 'offset' => 9899, 'sort' => 'date_created:desc'], $q);
        self::assertStringNotContainsString('name', json_encode($r));
    }

    public function testListClaimsRejectsBadFiltersWithoutCallingMl(): void
    {
        $this->client->expects(self::never())->method('sendCommunication');
        self::assertSame('invalid_status', $this->api->listClaims($this->provider, self::SELLER, 'pending')['error']);
        self::assertSame('invalid_order_id', $this->api->listClaims($this->provider, self::SELLER, null, null, null, '1', '2')['error']);
        self::assertSame('invalid_pack_id', $this->api->listClaims($this->provider, self::SELLER, null, null, null, null, 'abc')['error']);
        self::assertSame('seller_not_configured', $this->api->listClaims($this->provider, '')['error']);
    }

    public function testGetClaimJoinsDetailReputationAndRefusesAClaimOfAnotherSeller(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['send_message_to_complainant'])],
            'GET ' . $this->path('/detail') => [200, ['due_date' => '2026-12-30T10:00:00.000-04:00', 'action_responsible' => 'seller', 'title' => 'Reclamação', 'description' => 'Responda', 'problem' => 'Produto veio com defeito', 'extra' => 'x']],
            'GET ' . $this->path('/affects-reputation') => [200, ['affects_reputation' => 'affected', 'has_incentive' => true, 'due_date' => null]],
        ]);
        $r = $this->api->getClaim($this->provider, self::SELLER, self::CLAIM);
        self::assertSame('seller', $r['detail']['action_responsible']);
        self::assertArrayNotHasKey('extra', $r['detail']);
        self::assertSame('affected', $r['affects_reputation']['affects_reputation']);
        self::assertSame('send_message_to_complainant', $r['claim']['seller_actions'][0]['action']);

        $other = $this->api->getClaim($this->provider, '999', self::CLAIM);
        self::assertSame('claim_not_found', $other['error']);
        self::assertSame('invalid_claim_id', $this->api->getClaim($this->provider, self::SELLER, '12a')['error']);
    }

    public function testMessagesKeepTheTextButNotAnythingElseAndEvidencesDropReceiverData(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['add_shipping_evidence'])],
            'GET ' . $this->path('/messages') => [200, [['sender_role' => 'complainant', 'receiver_role' => 'respondent', 'message' => 'Chegou quebrado', 'date_created' => '2026-12-20T10:00:00.000-04:00', 'status' => 'available', 'stage' => 'claim',
                'message_moderation' => ['status' => 'clean', 'reason' => null], 'attachments' => [['filename' => 'a.jpg', 'original_filename' => 'minha-casa.jpg', 'size' => 10, 'type' => 'image/jpeg']], 'hash' => 'h1']]],
            'GET ' . $this->path('/evidences') => [200, [['type' => 'shipping_evidence', 'shipping_method' => 'entrusted', 'shipping_company_name' => 'Total', 'tracking_number' => 'X1', 'date_shipped' => '2026-12-10', 'receiver_name' => 'Fulano de Tal', 'receiver_id' => '123', 'receiver_email' => 'a@b.com', 'attachments' => []]]],
        ]);
        $m = $this->api->getClaimMessages($this->provider, self::SELLER, self::CLAIM);
        self::assertSame('Chegou quebrado', $m['messages'][0]['message']);
        self::assertSame('a.jpg', $m['messages'][0]['attachments'][0]['filename']);
        self::assertStringNotContainsString('minha-casa', json_encode($m));

        $e = $this->api->getClaimEvidences($this->provider, self::SELLER, self::CLAIM);
        self::assertTrue($e['can_add_shipping_evidence']);
        self::assertTrue($e['evidences'][0]['has_receiver_data']);
        self::assertStringNotContainsString('Fulano', json_encode($e));
        self::assertStringNotContainsString('a@b.com', json_encode($e));
    }

    public function testSendClaimMessageValidatesTheActionThenSendsAndReportsBeforeAfter(): void
    {
        $messages = [[200, [['sender_role' => 'complainant', 'receiver_role' => 'respondent', 'message' => 'Quero o dinheiro', 'date_created' => '2026-12-20T10:00:00.000-04:00', 'status' => 'available']]],
            [200, [['sender_role' => 'respondent', 'receiver_role' => 'complainant', 'message' => 'Vamos resolver', 'date_created' => '2026-12-22T10:00:00.000-04:00', 'status' => 'available', 'message_moderation' => ['status' => 'clean']],
                ['sender_role' => 'complainant', 'receiver_role' => 'respondent', 'message' => 'Quero o dinheiro', 'date_created' => '2026-12-20T10:00:00.000-04:00', 'status' => 'available']]]];
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['send_message_to_complainant'])],
            'GET ' . $this->path('/messages') => $messages,
            'POST ' . $this->path('/actions/send-message') => [201, []],
        ]);
        $r = $this->api->sendClaimMessage($this->provider, self::SELLER, self::CLAIM, 'complainant', "  Vamos resolver  ");

        self::assertTrue($r['success']);
        self::assertTrue($r['changed']);
        self::assertSame(1, $r['before']['messages']['total']);
        self::assertSame(2, $r['after']['messages']['total']);
        self::assertSame('Vamos resolver', $r['after']['messages']['last']['message']);
        self::assertSame(['receiver_role' => 'complainant', 'message' => 'Vamos resolver'], $this->posts()[0][3]);
        if ($this->logs !== []) {
            $log = $this->logged('send_claim_message changed');
            self::assertNotNull($log);
            self::assertSame(self::CLAIM, $log['resource']);
            self::assertSame('Vamos resolver', $log['request']['message']);
            self::assertStringNotContainsString('token', strtolower(json_encode($log)));
        }
    }

    public function testSendClaimMessageRefusedWhenTheSellerHasNoSuchActionOrTheClaimIsClosed(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['send_message_to_mediator'])],
            'GET ' . $this->path('/messages') => [200, []],
        ]);
        $r = $this->api->sendClaimMessage($this->provider, self::SELLER, self::CLAIM, 'complainant', 'Olá');
        self::assertFalse($r['success']);
        self::assertSame('action_not_available', $r['error']);
        self::assertSame(['send_message_to_mediator'], $r['before']['claim']['seller_actions']);
        self::assertSame([], $this->posts());
        if ($this->logs !== []) {
            self::assertNotNull($this->logged('send_claim_message refused'));
        }

        self::assertSame('invalid_receiver', MercadoLivreClaims::validateMessage('x', 'respondent', ['status' => 'opened', 'seller_is_party' => true])['error']);
        self::assertSame('invalid_text', MercadoLivreClaims::validateMessage(str_repeat('a', 2001), 'mediator', ['status' => 'opened', 'seller_is_party' => true])['error']);
        self::assertSame('claim_closed', MercadoLivreClaims::validateMessage('oi', 'mediator', ['status' => 'closed', 'seller_is_party' => true, 'seller_actions' => []])['error']);
    }

    public function testOpenDisputeNeedsTheAction(): void
    {
        $this->route([
            'GET ' . $this->path() => [[200, self::claim(['open_dispute'])], [200, self::claim(['send_message_to_mediator'], 'opened', 'dispute')]],
            'POST ' . $this->path('/actions/open-dispute') => [200, ['stage' => 'dispute']],
        ]);
        $r = $this->api->openDispute($this->provider, self::SELLER, self::CLAIM);
        self::assertTrue($r['changed']);
        self::assertSame('claim', $r['before']['claim']['stage']);
        self::assertSame('dispute', $r['after']['claim']['stage']);
        self::assertNull($this->posts()[0][3]);
    }

    public function testRefundAndPartialRefundNeedConfirmationAndThePermittedPercentages(): void
    {
        $offers = [200, ['currency_id' => 'BRL', 'available_offers' => [['amount' => 40.0, 'percentage' => 40.0], ['amount' => 50.0, 'percentage' => 50.0], ['amount' => 100.0, 'percentage' => 100.0]],
            'recommendations' => [], 'restrictions' => [['percentage' => 40.0, 'reason' => 'parex_rejected', 'type' => 'minimum']]]];
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['refund', 'allow_partial_refund'])],
            'GET ' . $this->path('/expected-resolutions') => [200, [['player_role' => 'complainant', 'expected_resolution' => 'return_product', 'status' => 'pending', 'details' => []]]],
            'GET ' . $this->path('/partial-refund/available-offers') => $offers,
            'POST ' . $this->path('/expected-resolutions/partial-refund') => [200, []],
            'POST ' . $this->path('/expected-resolutions/refund') => [200, []],
        ]);
        $noConfirm = $this->api->refund($this->provider, self::SELLER, self::CLAIM, false);
        self::assertSame('confirmation_required', $noConfirm['error']);
        self::assertSame([], $this->posts());

        self::assertSame('percentage_not_offered', $this->api->partialRefund($this->provider, self::SELLER, self::CLAIM, 35, true)['error']);
        self::assertSame('invalid_percentage', $this->api->partialRefund($this->provider, self::SELLER, self::CLAIM, 100, true)['error']);
        self::assertSame([], $this->posts());

        $ok = $this->api->partialRefund($this->provider, self::SELLER, self::CLAIM, 50, true);
        self::assertTrue($ok['changed']);
        self::assertSame(['percentage' => 50.0], $this->posts()[0][3]);
        self::assertSame('return_product', $ok['before']['expected_resolutions'][0]['expected_resolution']);

        $full = $this->api->refund($this->provider, self::SELLER, self::CLAIM, true);
        self::assertTrue($full['changed']);
        self::assertSame('/post-purchase/v1/claims/' . self::CLAIM . '/expected-resolutions/refund', $this->posts()[1][1]);
        if ($this->logs !== []) {
            self::assertNotNull($this->logged('refund changed'));
        }
    }

    public function testPartialRefundBelowTheMinimumIsRefused(): void
    {
        $r = MercadoLivreClaims::validatePartialRefund(30, ['available_offers' => [['percentage' => 30.0, 'amount' => 3.0]], 'restrictions' => [['percentage' => 40.0, 'reason' => 'parex_rejected', 'type' => 'minimum']]]);
        self::assertSame('percentage_below_minimum', $r['error']);
    }

    public function testAllowReturnAndTheClosedClaimGuard(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['allow_return'])],
            'GET ' . $this->path('/expected-resolutions') => [200, []],
            'POST ' . $this->path('/expected-resolutions/allow-return') => [200, []],
        ]);
        self::assertTrue($this->api->allowReturn($this->provider, self::SELLER, self::CLAIM)['changed']);
        self::assertSame('claim_closed', MercadoLivreClaims::validateActionable(['status' => 'closed', 'seller_is_party' => true], 'refund')['error']);
    }

    public function testShippingEvidenceIsValidatedPerMethodAndNeverLogsReceiverData(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['add_shipping_evidence'])],
            'GET ' . $this->path('/evidences') => [[200, []], [200, []], [200, [['type' => 'shipping_evidence', 'shipping_method' => 'entrusted', 'shipping_company_name' => 'Total', 'receiver_name' => 'Fulano', 'attachments' => []]]]],
            'POST ' . $this->path('/actions/evidences') => [201, []],
        ]);
        $input = ['type' => 'shipping_evidence', 'shipping_method' => 'entrusted', 'shipping_company_name' => 'Total', 'destination_agency' => 'Agência Centro', 'date_shipped' => '2026-12-18', 'receiver_name' => 'Fulano de Tal', 'receiver_id' => '12345678', 'tracking_number' => 'XX1'];
        self::assertSame('invalid_receiver_name', $this->api->addShippingEvidence($this->provider, self::SELLER, self::CLAIM, array_diff_key($input, ['receiver_name' => 1]), true)['error']);
        self::assertSame('confirmation_required', $this->api->addShippingEvidence($this->provider, self::SELLER, self::CLAIM, $input, false)['error']);
        self::assertSame([], $this->posts());

        $r = $this->api->addShippingEvidence($this->provider, self::SELLER, self::CLAIM, $input, true);
        self::assertTrue($r['changed']);
        self::assertSame([], $r['before']['evidences']);
        self::assertSame(1, count($r['after']['evidences']));
        self::assertSame('Fulano de Tal', $this->posts()[0][3]['receiver_name']);
        if ($this->logs !== []) {
            $log = $this->logged('add_shipping_evidence changed');
            self::assertSame('[omitted]', $log['request']['receiver_name']);
            self::assertSame('[omitted]', $log['request']['receiver_id']);
            self::assertStringNotContainsString('Fulano', json_encode($this->logs));
        }
        self::assertStringNotContainsString('Fulano', json_encode($r));
    }

    public function testEvidenceRulesPromiseMailAndDisputeStage(): void
    {
        self::assertSame(['type' => 'handling_shipping_evidence', 'handling_date' => '2026-12-30'], MercadoLivreClaims::validateEvidence(['type' => 'handling_shipping_evidence', 'handling_date' => '2026-12-30'], '1')['request']);
        self::assertSame('invalid_date', MercadoLivreClaims::validateEvidence(['type' => 'handling_shipping_evidence', 'handling_date' => 'amanhã'], '1')['error']);
        self::assertSame('invalid_shipping_method', MercadoLivreClaims::validateEvidence(['shipping_method' => 'pombo'], '1')['error']);
        self::assertSame('invalid_attachments', MercadoLivreClaims::validateEvidence(['shipping_method' => 'mail', 'attachments' => ['../x']], '1')['error']);
        self::assertTrue(MercadoLivreClaims::validateEvidence(['shipping_method' => 'mail', 'shipping_company_name' => 'Correios', 'date_shipped' => '2026-12-18T10:00:00.000-03:00'], '1')['ok']);

        $this->route(['GET ' . $this->path() => [200, self::claim(['add_shipping_evidence'], 'opened', 'dispute')]]);
        $r = $this->api->addShippingEvidence($this->provider, self::SELLER, self::CLAIM, ['shipping_method' => 'mail', 'shipping_company_name' => 'Correios', 'date_shipped' => '2026-12-18'], true);
        self::assertSame('action_not_available', $r['error']);
    }

    public function testClaimReturnShowsStatusReviewsAndCostWithoutAddresses(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['return_review_ok'])],
            'GET /post-purchase/v2/claims/' . self::CLAIM . '/returns' => [200, ['id' => 57341011, 'claim_id' => 5204934310, 'status' => 'delivered', 'subtype' => 'return_total', 'status_money' => 'retained', 'refund_at' => 'delivered', 'related_entities' => ['reviews'],
                'shipments' => [['shipment_id' => 43810672299, 'status' => 'delivered', 'type' => 'return', 'tracking_number' => 'T1', 'destination' => ['name' => 'warehouse', 'shipping_address' => ['address_line' => 'Av. X 3333', 'zip_code' => '07750020', 'city' => ['name' => 'Cajamar'], 'state' => ['name' => 'São Paulo']]]]],
                'orders' => [['order_id' => 2000008026430162, 'item_id' => 'MLB1', 'context_type' => 'total', 'total_quantity' => 1, 'return_quantity' => 1]]]],
            'GET /post-purchase/v1/returns/57341011/reviews' => [200, ['reviews' => [['resource' => 'order', 'resource_id' => 2000008026430162, 'method' => 'triage', 'resource_reviews' => [['status' => 'success', 'product_condition' => 'unsaleable', 'seller_reason' => 'SRF2']]]]]],
            'GET ' . $this->path('/charges/return-cost') => [200, ['currency_id' => 'BRL', 'amount' => 42.9, 'amount_usd' => 7.5]],
        ]);
        $r = $this->api->getClaimReturn($this->provider, self::SELLER, self::CLAIM);
        self::assertSame('57341011', $r['return']['id']);
        self::assertSame('Cajamar', $r['return']['shipments'][0]['destination_city']);
        self::assertSame('unsaleable', $r['reviews'][0]['resource_reviews'][0]['product_condition']);
        self::assertSame(42.9, $r['return_cost']['amount']);
        self::assertTrue($r['can_review_ok']);
        self::assertFalse($r['can_review_fail']);
        self::assertStringNotContainsString('Av. X', json_encode($r));
        self::assertStringNotContainsString('07750020', json_encode($r));
    }

    public function testReturnReviewOkSendsAnEmptyObjectAndFailedNeedsAKnownReason(): void
    {
        $return = [200, ['id' => 57341011, 'claim_id' => 5204934310, 'status' => 'delivered', 'shipments' => [], 'orders' => []]];
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['return_review_ok', 'return_review_fail'])],
            'GET /post-purchase/v2/claims/' . self::CLAIM . '/returns' => $return,
            'GET /post-purchase/v1/returns/reasons' => [200, [['id' => 'SRF2', 'name' => 'product_damaged', 'detail' => 'danificado', 'apply' => ['order']], ['id' => 'SRF3', 'name' => 'return_incomplete', 'detail' => 'incompleta', 'apply' => ['order']]]],
            'POST /post-purchase/v1/returns/57341011/return-review' => [200, []],
        ]);
        $ok = $this->api->reviewReturn($this->provider, self::SELLER, self::CLAIM, [], true);
        self::assertTrue($ok['changed']);
        self::assertSame([], $this->posts()[0][3]);

        self::assertSame('invalid_reason', $this->api->reviewReturn($this->provider, self::SELLER, self::CLAIM, ['reason' => 'XYZ', 'message' => 'm'], true)['error']);
        self::assertSame('attachments_required', $this->api->reviewReturn($this->provider, self::SELLER, self::CLAIM, ['reason' => 'SRF2', 'message' => 'danificado'], true)['error']);
        self::assertSame('invalid_text', $this->api->reviewReturn($this->provider, self::SELLER, self::CLAIM, ['reason' => 'SRF3', 'message' => ''], true)['error']);
        self::assertCount(1, $this->posts());

        $fail = $this->api->reviewReturn($this->provider, self::SELLER, self::CLAIM, ['reason' => 'SRF3', 'message' => 'Faltam peças', 'order_id' => '2000008026430162'], true);
        self::assertTrue($fail['changed']);
        self::assertSame([['reason' => 'SRF3', 'message' => 'Faltam peças', 'order_id' => 2000008026430162]], $this->posts()[1][3]);
    }

    public function testMlErrorsAreSanitizedAndLeaveTheClaimUntouched(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['open_dispute'])],
            'POST ' . $this->path('/actions/open-dispute') => [400, ['message' => 'Action open_dispute not available', 'error' => 'bad_request', 'access_token' => 'APP_USR-secret']],
        ]);
        $r = $this->api->openDispute($this->provider, self::SELLER, self::CLAIM);
        self::assertFalse($r['success']);
        self::assertFalse($r['changed']);
        self::assertSame('mercadolivre_error', $r['error']);
        self::assertSame(400, $r['http_status']);
        self::assertStringNotContainsString('APP_USR', json_encode($r));
        if ($this->logs !== []) {
            self::assertNotNull($this->logged('open_dispute failed'));
        }
    }

    public function testHistoryAndResolutions(): void
    {
        $this->route([
            'GET ' . $this->path() => [200, self::claim(['allow_partial_refund'])],
            'GET ' . $this->path('/actions-history') => [200, [['action_name' => 'open_claim', 'player_role' => 'complainant', 'claim_stage' => null, 'claim_status' => null, 'date_created' => '2026-12-20T08:00:00.000-04:00']]],
            'GET ' . $this->path('/status-history') => [200, [['stage' => 'claim', 'status' => 'opened', 'date' => '2026-12-20T08:00:00.000-04:00', 'change_by' => 'complainant']]],
            'GET ' . $this->path('/expected-resolutions') => [200, [['player_role' => 'complainant', 'user_id' => 1, 'expected_resolution' => 'return_product', 'status' => 'pending', 'details' => [['key' => 'percentage', 'value' => '50.0']]]]],
            'GET ' . $this->path('/partial-refund/available-offers') => [200, ['currency_id' => 'BRL', 'available_offers' => [['amount' => 10.0, 'percentage' => 50.0]], 'recommendations' => [], 'restrictions' => []]],
        ]);
        $h = $this->api->getClaimHistory($this->provider, self::SELLER, self::CLAIM);
        self::assertSame('open_claim', $h['actions'][0]['action_name']);
        self::assertSame('opened', $h['status_history'][0]['status']);
        $r = $this->api->getClaimResolutions($this->provider, self::SELLER, self::CLAIM);
        self::assertSame('50.0', $r['expected_resolutions'][0]['details']['percentage']);
        self::assertSame(50.0, $r['partial_refund_offers']['available_offers'][0]['percentage']);
    }
}
