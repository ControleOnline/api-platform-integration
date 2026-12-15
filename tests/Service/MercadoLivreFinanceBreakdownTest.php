<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreFinanceBreakdown as B;
use PHPUnit\Framework\TestCase;

/** Payloads trimmed from real Mercado Livre / Mercado Pago answers (api-platform-integration#173). */
class MercadoLivreFinanceBreakdownTest extends TestCase
{
    private static function charge(string $name, string $type, string $to, float $original, float $refunded = 0.0): array
    {
        return ['name' => $name, 'type' => $type, 'accounts' => ['from' => 'collector', 'to' => $to], 'amounts' => ['original' => $original, 'refunded' => $refunded]];
    }

    private static function byKey(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $out[$entry['key']] = $entry;
        }

        return $out;
    }

    public function testFullSaleBooksRevenueFeesAndShippingAndReconciles(): void
    {
        $order = ['id' => 2000019255243884, 'seller' => ['id' => 18961168], 'payments' => [['id' => 186934149246]]];
        $payment = [
            'id' => 186934149246, 'status' => 'approved', 'transaction_amount' => 343, 'shipping_amount' => 0,
            'transaction_amount_refunded' => 0, 'money_release_date' => '2026-11-02T14:33:52.000-04:00', 'money_release_status' => 'released',
            'transaction_details' => ['net_received_amount' => 244.23, 'total_paid_amount' => 343],
            'charges_details' => [
                self::charge('mp_financing_fee', 'fee', 'mp', 24.01),
                self::charge('mp_processing_fee', 'fee', 'mp', 9.43),
                self::charge('ml_sale_fee', 'fee', 'ml', 14.58),
                self::charge('shp_fulfillment', 'shipping', '1745333938', 50.75),
            ],
        ];

        $result = B::forSale($order, [$payment]);
        $entries = self::byKey($result['entries']);

        self::assertSame(343.0, $entries['186934149246:sale']['amount']);
        self::assertSame('2026-11-02', $entries['186934149246:sale']['date']);
        self::assertTrue($entries['186934149246:sale']['paid']);
        self::assertSame(24.01, $entries['186934149246:financing']['amount']);
        self::assertSame(9.43, $entries['186934149246:mp_fee']['amount']);
        self::assertSame('mercadopago', $entries['186934149246:mp_fee']['counterparty']);
        self::assertSame(14.58, $entries['186934149246:sale_fee']['amount']);
        self::assertSame(50.75, $entries['186934149246:shipping']['amount']);
        self::assertArrayNotHasKey('186934149246:refund', $entries);
        self::assertSame(244.23, $result['reconciliation'][0]['computed_net']);
        self::assertSame(0.0, $result['reconciliation'][0]['difference']);
    }

    public function testRefundedSaleWithBuyerShippingNetsToZero(): void
    {
        $payment = [
            'id' => 141239239571, 'status' => 'refunded', 'status_detail' => 'bpp_refunded', 'transaction_amount' => 35, 'shipping_amount' => 10.99,
            'transaction_amount_refunded' => 45.99, 'money_release_date' => '2026-01-15T05:18:25.000-04:00', 'money_release_status' => 'released',
            'transaction_details' => ['net_received_amount' => 22.2],
            'refunds' => [['amount' => 45.99, 'date_created' => '2026-02-06T23:36:14.000-04:00']],
            'charges_details' => [
                self::charge('shp_fulfillment', 'shipping', '1745333938', 10.99, 10.99),
                self::charge('mp_processing_fee', 'fee', 'mp', 0.04, 0.04),
                self::charge('ml_sale_fee', 'fee', 'ml', 12.76, 12.76),
            ],
        ];

        $result = B::forSale(['id' => 2000014700329148], [$payment]);
        $entries = self::byKey($result['entries']);

        self::assertSame(45.99, $entries['141239239571:sale']['amount']);
        self::assertSame(45.99, $entries['141239239571:refund']['amount']);
        self::assertSame('2026-02-07', $entries['141239239571:refund']['date']);
        self::assertCount(2, $entries, 'fees fully given back are not booked');
        self::assertSame(0.0, $result['reconciliation'][0]['computed_net']);
        self::assertSame(0.0, $result['reconciliation'][0]['difference']);
    }

    public function testRejectedPaymentIsIgnoredAndOrderFallbackUsesSaleFeeAndSellerShipping(): void
    {
        $order = [
            'id' => 1, 'seller' => ['id' => 9], 'date_created' => '2026-10-01T10:00:00.000-04:00',
            'order_items' => [['quantity' => 2, 'sale_fee' => 3.5]],
        ];
        $payments = [
            ['id' => 10, 'status' => 'rejected', 'transaction_amount' => 50],
            ['id' => 11, 'status' => 'approved', 'transaction_amount' => 50, 'shipping_cost' => 0, 'transaction_amount_refunded' => 0, 'date_approved' => '2026-10-01T10:00:00.000-04:00'],
        ];
        $costs = ['senders' => [['user_id' => 9, 'cost' => 12.4]]];

        $result = B::forSale($order, $payments, $costs);
        $entries = self::byKey($result['entries']);

        self::assertArrayNotHasKey('10:sale', $entries);
        self::assertSame(7.0, $entries['11:sale_fee']['amount']);
        self::assertSame(12.4, $entries['11:shipping']['amount']);
        self::assertFalse($entries['11:sale']['paid']);
        self::assertSame('order', $result['reconciliation'][0]['source']);
        self::assertSame(30.6, $result['reconciliation'][0]['computed_net']);
    }

    public function testBillingPeriodBooksOffBillChargesFullAndAdvanceOnly(): void
    {
        $ml = [
            ['charge_info' => ['detail_id' => 1, 'detail_type' => 'CHARGE', 'detail_sub_type' => 'PADS', 'debited_from_operation' => 'NO', 'detail_amount' => 41.54, 'creation_date_time' => '2026-10-18T04:49:50', 'transaction_detail' => 'Product Ads'], 'marketplace_info' => ['marketplace' => 'MCLICS']],
            ['charge_info' => ['detail_id' => 2, 'detail_type' => 'CHARGE', 'detail_sub_type' => 'PADS', 'debited_from_operation' => 'NO', 'detail_amount' => 62.14, 'creation_date_time' => '2026-11-01T04:35:53', 'transaction_detail' => 'Product Ads'], 'marketplace_info' => ['marketplace' => 'MCLICS']],
            ['charge_info' => ['detail_id' => 3, 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CVVML', 'debited_from_operation' => 'YES', 'detail_amount' => 10.0, 'creation_date_time' => '2026-11-01T04:35:53', 'transaction_detail' => 'Custo por vender'], 'marketplace_info' => ['marketplace' => 'CORE']],
            ['charge_info' => ['detail_id' => 4, 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CXDED', 'debited_from_operation' => 'NO', 'detail_amount' => 9.79, 'creation_date_time' => '2026-11-06T09:53:26', 'transaction_detail' => 'Devolução'], 'marketplace_info' => ['marketplace' => 'SHIPPING']],
            ['charge_info' => ['detail_id' => 5, 'detail_type' => 'BONUS', 'detail_sub_type' => 'BXDED', 'debited_from_operation' => 'INAPPLICABLE', 'detail_amount' => 9.79, 'charge_bonified_id' => 4, 'creation_date_time' => '2026-11-07T09:53:26', 'transaction_detail' => 'Cancelamento'], 'marketplace_info' => ['marketplace' => 'SHIPPING']],
            ['charge_info' => ['detail_id' => 6, 'detail_type' => 'CHARGE', 'detail_sub_type' => 'CFWA', 'debited_from_operation' => 'NO', 'detail_amount' => 1.0, 'creation_date_time' => '2026-11-06T09:53:26', 'transaction_detail' => 'Armazenamento'], 'marketplace_info' => ['marketplace' => 'SHIPPING']],
        ];
        $full = [
            ['charge_info' => ['detail_type' => 'CHARGE', 'detail_sub_type' => 'CFWA', 'detail_amount' => 0.5, 'creation_date_time' => '2026-11-06T09:53:26', 'transaction_detail' => 'Armazenamento']],
            ['charge_info' => ['detail_type' => 'CHARGE', 'detail_sub_type' => 'CFRS', 'detail_amount' => 2.75, 'creation_date_time' => '2026-11-08T09:53:26', 'transaction_detail' => 'Retirada']],
        ];
        $mp = [['charge_info' => ['detail_type' => 'CHARGE', 'detail_sub_type' => 'CSHIA', 'detail_amount' => 37.4, 'creation_date_time' => '2026-10-23T11:07:04', 'transaction_detail' => 'Antecipação']]];

        $entries = self::byKey(B::forBillingPeriod('2026-11-01', $ml, $full, $mp, true));

        self::assertSame(41.54, $entries['billing:2026-11-01:ads:2026-10']['amount']);
        self::assertSame(62.14, $entries['billing:2026-11-01:ads:2026-11']['amount']);
        self::assertSame(3.25, $entries['billing:2026-11-01:full:2026-11']['amount'], 'Full only from full/details');
        self::assertSame(37.4, $entries['billing:2026-11-01:advance:2026-10']['amount']);
        self::assertArrayNotHasKey('billing:2026-11-01:shipping:2026-11', $entries, 'charge cancelled by its bonus');
        self::assertArrayNotHasKey('billing:2026-11-01:sale_fee:2026-11', $entries, 'charges taken from the sale are booked per order');
        self::assertTrue($entries['billing:2026-11-01:ads:2026-10']['paid']);
    }

    public function testChargeCategories(): void
    {
        self::assertSame(B::CATEGORY_SHIPPING, B::chargeCategory('shp_cross_docking', 'shipping'));
        self::assertSame(B::CATEGORY_FINANCING, B::chargeCategory('mp_financing_1x_fee', 'fee'));
        self::assertSame(B::CATEGORY_MP_FEE, B::chargeCategory('mp_processing_fee', 'fee'));
        self::assertSame(B::CATEGORY_SALE_FEE, B::chargeCategory('ml_sale_fee', 'fee'));
        self::assertSame(B::CATEGORY_TAX, B::chargeCategory('iibb', 'tax'));
        self::assertSame(B::CATEGORY_OTHER, B::chargeCategory('something_new', 'fee'));
    }
}
