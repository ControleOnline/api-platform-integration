<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreSalesApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Orders, packs, payments, shipments/labels, feedback and billing (api-platform-integration#434). Mercado Livre is mocked. */
final class MercadoLivreSalesApiTest extends TestCase
{
    private const SELLER = '419059118';
    private const ORDER = '2000008026430162';

    private MercadoLivreClient&MockObject $client;
    private MercadoLivreSalesApi $api;
    private People $provider;
    /** @var list<array{string, string, array, mixed, array}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreSalesApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivreSalesApi($this->client, $logger);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** @param array<string, list<array{int, mixed}>|array{int, mixed}> $routes answers by "METHOD path"; several entries are consumed in order */
    private function route(array $routes): void
    {
        $this->client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q, ?array $j, $prov = null, array $h = []) use (&$routes): array {
            $this->calls[] = [$m, $p, $q, $j, $h];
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

    private static function order(array $extra = []): array
    {
        return $extra + ['id' => 2000008026430162, 'status' => 'paid', 'status_detail' => null, 'date_created' => '2026-12-20T08:00:00.000-04:00', 'currency_id' => 'BRL', 'total_amount' => 150.0, 'paid_amount' => 160.0,
            'pack_id' => 2000008026430163, 'shipping' => ['id' => 44556677889], 'tags' => ['paid', 'pack_order'], 'cancel_detail' => null,
            'buyer' => ['id' => 1325224382, 'nickname' => 'COMPRADOR', 'first_name' => 'Maria', 'last_name' => 'Silva', 'email' => 'maria@example.com', 'phone' => ['number' => '11999999999'], 'billing_info' => ['doc_number' => '12345678901']],
            'seller' => ['id' => 419059118, 'nickname' => 'LOJA'],
            'order_items' => [['item' => ['id' => 'MLB1', 'title' => 'Capa', 'seller_sku' => 'CAPA-1', 'variation_id' => null], 'quantity' => 2, 'unit_price' => 75.0, 'sale_fee' => 9.0, 'listing_type_id' => 'gold_special']],
            'payments' => [['id' => 777, 'status' => 'approved', 'payment_type' => 'credit_card', 'payment_method_id' => 'master', 'installments' => 1, 'transaction_amount' => 150.0, 'shipping_cost' => 10.0, 'total_paid_amount' => 160.0, 'marketplace_fee' => 9.0, 'date_approved' => '2026-12-20T08:01:00.000-04:00', 'card' => ['cardholder' => ['name' => 'MARIA SILVA']], 'payer_id' => 1325224382]],
            'feedback' => ['buyer' => null, 'seller' => null]];
    }

    public function testOrderDoesNotPassBuyerPersonalData(): void
    {
        $this->route(['GET /orders/' . self::ORDER => [200, self::order()]]);
        $out = $this->api->getOrder($this->provider, self::SELLER, self::ORDER);

        self::assertTrue($out['success']);
        self::assertSame('1325224382', $out['order']['buyer_id']);
        self::assertSame('44556677889', $out['order']['shipping_id']);
        self::assertSame('2000008026430163', $out['order']['pack_id']);
        $json = json_encode($out);
        foreach (['Maria', 'Silva', 'maria@example.com', '11999999999', '12345678901', 'COMPRADOR', 'cardholder'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $json);
        }
        self::assertSame('CAPA-1', $out['order']['items'][0]['seller_sku']);
    }

    public function testOrderOfAnotherSellerIsNotFound(): void
    {
        $this->route(['GET /orders/' . self::ORDER => [200, self::order(['seller' => ['id' => 1]])]]);
        $out = $this->api->getOrderPayments($this->provider, self::SELLER, self::ORDER);

        self::assertFalse($out['success']);
        self::assertSame('order_not_found', $out['error']);
        self::assertSame('invalid_order_id', $this->api->getOrder($this->provider, self::SELLER, '12;3')['error']);
    }

    public function testPaymentsSummaryTotals(): void
    {
        $this->route(['GET /orders/' . self::ORDER => [200, self::order()]]);
        $out = $this->api->getOrderPayments($this->provider, self::SELLER, self::ORDER);

        self::assertSame(1, $out['summary']['approved']);
        self::assertSame(160.0, $out['summary']['approved_total']);
        self::assertSame(9.0, $out['summary']['marketplace_fee']);
        self::assertSame('777', $out['payments'][0]['id']);
        self::assertArrayNotHasKey('card', $out['payments'][0]);
    }

    public function testDiscountsAndOrderShipments(): void
    {
        $this->route([
            'GET /orders/' . self::ORDER => [200, self::order()],
            'GET /orders/' . self::ORDER . '/discounts' => [200, ['details' => [['type' => 'coupon', 'supplier' => ['seller' => 5]]], 'currency_id' => 'BRL']],
            'GET /orders/' . self::ORDER . '/shipments' => [200, [['id' => 44556677889, 'type' => 'forward']]],
        ]);
        $d = $this->api->getOrderDiscounts($this->provider, self::SELLER, self::ORDER);
        self::assertSame('coupon', $d['discounts'][0]['type']);
        $s = $this->api->getOrderShipments($this->provider, self::SELLER, self::ORDER);
        self::assertSame([['id' => '44556677889', 'type' => 'forward']], $s['shipments']);
    }

    public function testPackAndNotes(): void
    {
        $this->route([
            'GET /packs/2000008026430163' => [200, ['id' => 2000008026430163, 'status' => 'paid', 'orders' => [['id' => 1], ['id' => 2]], 'shipment' => ['id' => 44556677889]]],
            'GET /packs/2000008026430163/notes' => [200, [['id' => 'n1', 'note' => 'ok', 'source_bu' => 'integrator']]],
        ]);
        $pack = $this->api->getPack($this->provider, self::SELLER, '2000008026430163');
        self::assertSame(['1', '2'], $pack['pack']['order_ids']);
        self::assertSame('44556677889', $pack['pack']['shipment_id']);
        $notes = $this->api->listPackNotes($this->provider, self::SELLER, '2000008026430163');
        self::assertSame(1, $notes['count']);
        self::assertSame('true', $this->calls[array_key_last($this->calls)][4]['X-Public']);
        self::assertSame('pack_not_found', $this->api->getPack($this->provider, self::SELLER, '99')['error']);
    }

    public function testAddPackNoteRecordsBeforeAndAfter(): void
    {
        $this->route([
            'GET /packs/5' => [200, ['id' => 5, 'orders' => []]],
            'GET /packs/5/notes' => [[200, []], [200, [['id' => 'n1', 'note' => 'segredo interno']]]],
            'POST /packs/5/notes' => [201, ['note' => ['id' => 'n1', 'note' => 'segredo interno', 'source_bu' => 'integrator', 'seller_id' => 1]]],
        ]);
        $out = $this->api->addPackNote($this->provider, self::SELLER, '5', '  segredo interno ');

        self::assertTrue($out['changed']);
        self::assertSame(0, $out['before']['notes']);
        self::assertSame(1, $out['after']['notes']);
        $post = array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'POST'))[0];
        self::assertSame(['note' => 'segredo interno'], $post[3]);
        self::assertSame('true', $post[4]['X-Public']);
        if ($this->logs !== []) {
            self::assertStringNotContainsString('segredo interno', json_encode($this->logs));
        }
        self::assertSame('invalid_note', $this->api->addPackNote($this->provider, self::SELLER, '5', str_repeat('x', 301))['error']);
        self::assertSame('invalid_note', $this->api->addPackNote($this->provider, self::SELLER, '5', '  ')['error']);
    }

    private static function shipment(string $status = 'ready_to_ship', array $extra = []): array
    {
        return $extra + ['id' => 44556677889, 'status' => $status, 'substatus' => 'ready_to_print', 'mode' => 'me2', 'logistic_type' => 'drop_off', 'tracking_number' => 'ML123', 'order_id' => 2000008026430162, 'sender_id' => 419059118,
            'date_created' => '2026-12-20T08:00:00.000-04:00', 'last_updated' => '2026-12-20T09:00:00.000-04:00',
            'shipping_option' => ['cost' => 18.5, 'list_cost' => 30.0, 'currency_id' => 'BRL', 'estimated_delivery_final' => ['date' => '2026-12-27T00:00:00.000-04:00']],
            'receiver_address' => ['address_line' => 'Rua A 10', 'receiver_name' => 'Maria Silva', 'receiver_phone' => '119', 'city' => ['name' => 'São Paulo'], 'state' => ['name' => 'São Paulo'], 'zip_code' => '01000000']];
    }

    public function testShipmentKeepsCostsAndOnlyCityState(): void
    {
        $this->route(['GET /shipments/44556677889' => [200, self::shipment()]]);
        $out = $this->api->getShipment($this->provider, self::SELLER, '44556677889');

        self::assertSame('ready_to_ship', $out['shipment']['status']);
        self::assertSame(18.5, $out['shipment']['costs']['shipping_cost']);
        self::assertSame('São Paulo', $out['shipment']['destination']['city']);
        $json = (string) json_encode($out);
        foreach (['Rua A 10', 'Maria Silva', '119'] as $secret) {
            self::assertStringNotContainsString('"' . $secret . '"', $json);
        }
        self::assertSame('X-Format-New', array_key_first($this->calls[0][4]));
    }

    public function testShipmentOfAnotherSellerIsNotFound(): void
    {
        $this->route(['GET /shipments/44556677889' => [200, self::shipment('ready_to_ship', ['sender_id' => 2])]]);

        self::assertSame('shipment_not_found', $this->api->getShipment($this->provider, self::SELLER, '44556677889')['error']);
    }

    public function testLabelDownloadAnswersBeforeAfterAndNeverLogsContent(): void
    {
        $this->route(['GET /shipments/44556677889' => [[200, self::shipment('ready_to_ship')], [200, self::shipment('shipped', ['substatus' => 'printed'])]]]);
        $this->client->expects(self::once())->method('getShipmentLabels')->with(['44556677889'], 'pdf')->willReturn(['content' => '%PDF-1.4 label', 'content_type' => 'application/pdf']);
        $out = $this->api->getShipmentLabel($this->provider, self::SELLER, '44556677889', 'pdf');

        self::assertTrue($out['changed']);
        self::assertSame(base64_encode('%PDF-1.4 label'), $out['content_base64']);
        self::assertSame('ready_to_ship', $out['before']['status']);
        self::assertSame('printed', $out['after']['substatus']);
        if ($this->logs !== []) {
            self::assertStringNotContainsString(base64_encode('%PDF-1.4 label'), json_encode($this->logs));
        }
    }

    public function testLabelRefusedWhenShipmentCannotPrintAndInvalidType(): void
    {
        $this->route(['GET /shipments/44556677889' => [200, self::shipment('cancelled')]]);
        $this->client->expects(self::never())->method('getShipmentLabels');
        $out = $this->api->getShipmentLabel($this->provider, self::SELLER, '44556677889', 'pdf');

        self::assertSame('label_not_available', $out['error']);
        self::assertFalse($out['changed']);
        self::assertSame('invalid_response_type', $this->api->getShipmentLabel($this->provider, self::SELLER, '44556677889', 'png')['error']);
    }

    public function testLabelFailureAnswersSanitizedError(): void
    {
        $this->route(['GET /shipments/44556677889' => [200, self::shipment('ready_to_ship')]]);
        $this->client->method('getShipmentLabels')->willReturn(['error' => 'labels_request_failed', 'status' => 400, 'body' => ['message' => 'not ready']]);
        $out = $this->api->getShipmentLabel($this->provider, self::SELLER, '44556677889', 'zpl2');

        self::assertFalse($out['changed']);
        self::assertSame(400, $out['http_status']);
        self::assertSame('ready_to_ship', $out['before']['status']);
    }

    public function testSendFeedbackNeedsConfirmAndIsOnlyOnce(): void
    {
        $this->route([
            'GET /orders/' . self::ORDER => [200, self::order()],
            'GET /orders/' . self::ORDER . '/feedback' => [[200, []], [200, []], [200, ['sale' => ['id' => 9, 'rating' => 'positive', 'fulfilled' => true, 'role' => 'seller']]]],
            'POST /orders/' . self::ORDER . '/feedback' => [200, ['id' => 9]],
        ]);
        $notConfirmed = $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, true, 'positive', null, null, null, false);
        self::assertSame('confirmation_required', $notConfirmed['error']);
        self::assertSame([], array_filter($this->calls, static fn (array $c): bool => $c[0] === 'POST'));

        $out = $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, true, 'positive', ' Obrigado ', null, null, true);
        self::assertTrue($out['changed']);
        self::assertNull($out['before']['sale']);
        self::assertSame('positive', $out['after']['sale']['rating']);
        $post = array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'POST'))[0];
        self::assertSame(['fulfilled' => true, 'rating' => 'positive', 'message' => 'Obrigado'], $post[3]);
    }

    public function testSendFeedbackRefusedWhenAlreadyGivenOrInvalid(): void
    {
        $this->route([
            'GET /orders/' . self::ORDER => [200, self::order()],
            'GET /orders/' . self::ORDER . '/feedback' => [200, ['sale' => ['id' => 9, 'rating' => 'positive']]],
        ]);
        $out = $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, true, 'positive', null, null, null, true);
        self::assertSame('feedback_exists', $out['error']);
        self::assertFalse($out['changed']);
        self::assertSame('invalid_rating', $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, true, 'great', null, null, null, true)['error']);
        self::assertSame('invalid_fulfilled', $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, 'yes', 'positive', null, null, null, true)['error']);
        self::assertSame('invalid_reason', $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, false, 'neutral', null, null, null, true)['error']);
        self::assertSame('invalid_reason', $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, false, 'neutral', null, 'out of stock', null, true)['error']);
        self::assertSame('invalid_message', $this->api->sendOrderFeedback($this->provider, self::SELLER, self::ORDER, true, 'positive', str_repeat('x', 161), null, null, true)['error']);
    }

    public function testReplyFeedback(): void
    {
        $this->route([
            'GET /orders/' . self::ORDER => [200, self::order()],
            'GET /orders/' . self::ORDER . '/feedback' => [[200, ['purchase' => ['id' => 55, 'rating' => 'positive', 'reply' => null]]], [200, ['purchase' => ['id' => 55, 'rating' => 'positive', 'reply' => 'Obrigado!']]]],
            'POST /feedback/55/reply' => [200, []],
        ]);
        $out = $this->api->replyOrderFeedback($this->provider, self::SELLER, self::ORDER, 'Obrigado!');

        self::assertTrue($out['changed']);
        self::assertNull($out['before']['purchase']['reply']);
        self::assertSame('Obrigado!', $out['after']['purchase']['reply']);
        self::assertSame('invalid_reply', $this->api->replyOrderFeedback($this->provider, self::SELLER, self::ORDER, '')['error']);
    }

    public function testReplyFeedbackWithoutBuyerFeedbackOrAlreadyReplied(): void
    {
        $this->route([
            'GET /orders/' . self::ORDER => [200, self::order()],
            'GET /orders/' . self::ORDER . '/feedback' => [[200, ['sale' => ['id' => 1]]], [200, ['purchase' => ['id' => 55, 'reply' => 'ja']]]],
        ]);
        self::assertSame('feedback_not_found', $this->api->replyOrderFeedback($this->provider, self::SELLER, self::ORDER, 'oi')['error']);
        self::assertSame('reply_exists', $this->api->replyOrderFeedback($this->provider, self::SELLER, self::ORDER, 'oi')['error']);
    }

    public function testBillingReads(): void
    {
        $this->route([
            'GET /billing/integration/monthly/periods' => [200, ['total' => 2, 'results' => [['key' => '2026-11-01', 'amount' => 321.5, 'period_status' => 'CLOSED', 'period' => ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'], 'secret_internal' => 'x']]]],
            'GET /billing/integration/periods/key/2026-11-01/group/ML/payment/details' => [200, ['total' => 1, 'results' => [['payment_info' => ['payment_id' => 'abc1', 'payment_amount' => 300.5, 'amount_in_this_period' => 200, 'payment_status' => 'approved']]]]],
            'GET /billing/integration/payment/abc1/charges' => [200, ['payment_details' => [['payment_info' => ['payment_id' => 'abc1', 'association_amount' => 4500], 'charge_info' => ['detail_id' => 9, 'detail_description' => 'Tarifa']], ['payment_info' => ['association_amount' => 10.5], 'charge_info' => ['detail_id' => 10]]]]],
        ]);
        $periods = $this->api->listBillingPeriods($this->provider, 99);
        self::assertSame('2026-11-01', $periods['periods'][0]['key']);
        self::assertArrayNotHasKey('secret_internal', $periods['periods'][0]);
        self::assertSame(24, $this->calls[0][2]['limit']);
        $pay = $this->api->getBillingPayments($this->provider, '2026-11-01');
        self::assertSame('abc1', $pay['payments'][0]['payment_id']);
        self::assertSame(200, $pay['payments'][0]['amount_in_this_period']);
        $ch = $this->api->getBillingPaymentCharges($this->provider, 'abc1');
        self::assertSame(4510.5, $ch['total_associated']);
        self::assertSame('Tarifa', $ch['charges'][0]['charge']['detail_description']);
        self::assertSame('invalid_period_key', $this->api->getBillingPayments($this->provider, '2026-11')['error']);
        self::assertSame('invalid_payment_id', $this->api->getBillingPaymentCharges($this->provider, 'a/../b')['error']);
    }

    public function testMercadoLivreErrorsAreSanitized(): void
    {
        $this->route(['GET /orders/' . self::ORDER => [403, ['message' => 'forbidden', 'error' => 'forbidden']]]);
        $out = $this->api->getOrder($this->provider, self::SELLER, self::ORDER);

        self::assertFalse($out['success']);
        self::assertSame('mercadolivre_error', $out['error']);
        self::assertSame(403, $out['http_status']);
    }
}
