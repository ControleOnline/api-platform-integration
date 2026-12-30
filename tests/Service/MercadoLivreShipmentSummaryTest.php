<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use PHPUnit\Framework\TestCase;

class MercadoLivreShipmentSummaryTest extends TestCase
{
    /** api-platform-integration#584: the labels of one picking line sync only their carts with Mercado Livre. */
    public function testRefreshSyncsOnlyTheCartsOfTheWantedOrders(): void
    {
        $flex = ['logistic_type' => 'self_service'];
        $wanted = array_flip([74649]);

        self::assertTrue(MercadoLivreShipmentSummary::needsSync($flex, [74649], $wanted));
        // A wanted order that is not the first of its cart still syncs the cart.
        self::assertTrue(MercadoLivreShipmentSummary::needsSync($flex, [74600, 74649], $wanted));
        self::assertFalse(MercadoLivreShipmentSummary::needsSync($flex, [74600], $wanted));
        self::assertFalse(MercadoLivreShipmentSummary::needsSync($flex, [74600], []));
        // No order list ("imprimir todas", the pending panel): every cart, as before.
        self::assertTrue(MercadoLivreShipmentSummary::needsSync($flex, [74600], null));
        self::assertTrue(MercadoLivreShipmentSummary::needsSync([], [1], null));
    }

    public function testFulfillmentIsNeverSynced(): void
    {
        $full = ['logistic_type' => 'fulfillment'];
        self::assertFalse(MercadoLivreShipmentSummary::needsSync($full, [74649], null));
        self::assertFalse(MercadoLivreShipmentSummary::needsSync($full, [74649], array_flip([74649])));
    }

    public function testFlexQrCodeResolvesToShipmentId(): void
    {
        self::assertSame(
            ['type' => 'shipment', 'value' => '48840847318'],
            MercadoLivreShipmentSummary::parseScanCode('{"id":"48840847318","t":"lm","sender_id":18961168}')
        );
    }

    public function testFlexQrCodeWithTypographicQuotesResolvesToShipmentId(): void
    {
        self::assertSame(
            ['type' => 'shipment', 'value' => '48813586702'],
            MercadoLivreShipmentSummary::parseScanCode('{“id”:”48813586702”,”sender_id”:18961168,”hash_code”:null,”security_digit”:null}')
        );
    }

    public function testFlexQrCodeWithoutQuotesResolvesToShipmentId(): void
    {
        self::assertSame(
            ['type' => 'shipment', 'value' => '48813586702'],
            MercadoLivreShipmentSummary::parseScanCode('{id:48813586702,sender_id:18961168}')
        );
    }

    public function testFlexQrCodeWithSenderIdFirstResolvesToShipmentId(): void
    {
        self::assertSame(
            ['type' => 'shipment', 'value' => '48813586702'],
            MercadoLivreShipmentSummary::parseScanCode('{sender_id:18961168,id:48813586702,hash_code:null}')
        );
        self::assertSame(
            ['type' => 'shipment', 'value' => '48813586702'],
            MercadoLivreShipmentSummary::parseScanCode('{“sender_id”:18961168,“id”:”48813586702”}')
        );
    }

    public function testFlexQrCodeWithoutIdIsRejected(): void
    {
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode('{sender_id:18961168,hash_code:null}'));
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode('{“sender_id”:18961168,”t”:”lm”}'));
    }

    public function testAgencyBarcodeResolvesToShipmentId(): void
    {
        self::assertSame(['type' => 'shipment', 'value' => '48817298118'], MercadoLivreShipmentSummary::parseScanCode('48817298118'));
        self::assertSame(['type' => 'shipment', 'value' => '48840847318'], MercadoLivreShipmentSummary::parseScanCode(' 4884084 7318 '));
    }

    public function testDanfeBarcodeResolvesToInvoiceKey(): void
    {
        $key = str_repeat('3', 44);

        self::assertSame(['type' => 'invoice_key', 'value' => $key], MercadoLivreShipmentSummary::parseScanCode($key));
    }

    public function testUnknownCodesAreRejected(): void
    {
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode(''));
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode('SKU-A01'));
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode('123'));
        self::assertNull(MercadoLivreShipmentSummary::parseScanCode('{"t":"lm"}'));
    }

    public function testFullAndReturnsNeverPrintHere(): void
    {
        $base = ['status' => 'ready_to_ship', 'substatus' => 'ready_to_print'];

        self::assertTrue(MercadoLivreShipmentSummary::isPrintable($base + ['logistic_type' => 'self_service']));
        self::assertTrue(MercadoLivreShipmentSummary::isPrintable($base + ['logistic_type' => 'xd_drop_off']));
        self::assertFalse(MercadoLivreShipmentSummary::isPrintable($base + ['logistic_type' => 'fulfillment']));
        self::assertFalse(MercadoLivreShipmentSummary::isPrintable(['logistic_type' => 'self_service', 'status' => 'shipped', 'substatus' => '']));
        self::assertTrue(MercadoLivreShipmentSummary::isPrintable(['logistic_type' => 'self_service', 'status' => 'ready_to_ship', 'substatus' => 'printed']));
    }

    public function testRemoteRefreshKeepsLocalPrintMarks(): void
    {
        $summary = MercadoLivreShipmentSummary::fromRemote('48817298118', [
            'status' => 'ready_to_ship',
            'substatus' => 'printed',
            'logistic' => ['mode' => 'me2', 'type' => 'xd_drop_off'],
            'lead_time' => ['estimated_handling_limit' => ['date' => '2026-12-15T15:00:00.000-03:00']],
        ], ['printed_at' => '2026-12-15 09:00:00', 'packed_at' => null, 'invoice_key' => 'k']);

        self::assertSame('xd_drop_off', $summary['logistic_type']);
        self::assertSame('Agência', MercadoLivreShipmentSummary::modeLabel($summary));
        self::assertSame('2026-12-15 09:00:00', $summary['printed_at']);
        self::assertSame('k', $summary['invoice_key']);
        self::assertSame('2026-12-15T15:00:00.000-03:00', $summary['handling_limit']);
    }

    public function testSoldVariationIsDescribedForThePackPanel(): void
    {
        self::assertSame('Cor: Preto · Tamanho: M', MercadoLivreShipmentSummary::describeVariation([
            ['id' => 'COLOR', 'name' => 'Cor', 'value_id' => '52049', 'value_name' => 'Preto'],
            ['id' => 'SIZE', 'name' => 'Tamanho', 'value_name' => 'M'],
            ['id' => 'EMPTY', 'name' => 'Vazio', 'value_name' => ''],
        ]));
        self::assertSame('', MercadoLivreShipmentSummary::describeVariation(null));
    }

    public function testLogisticLabelNamesFullWithoutChangingModeLabel(): void
    {
        self::assertSame('Full', MercadoLivreShipmentSummary::logisticLabel(['logistic_type' => 'fulfillment']));
        self::assertSame('', MercadoLivreShipmentSummary::modeLabel(['logistic_type' => 'fulfillment']));
        self::assertSame('Flex', MercadoLivreShipmentSummary::logisticLabel(['logistic_type' => 'self_service']));
        self::assertSame('', MercadoLivreShipmentSummary::logisticLabel([]));
    }

    public function testWarehouseSurvivesRemoteRefresh(): void
    {
        $current = MercadoLivreShipmentSummary::withWarehouse(['logistic_type' => 'fulfillment'], 18, ' Full Mercado Livre ', 'fulfillment');
        $summary = MercadoLivreShipmentSummary::fromRemote('1', ['status' => 'shipped', 'logistic' => ['type' => 'fulfillment']], $current);

        self::assertSame(['id' => 18, 'name' => 'Full Mercado Livre', 'kind' => 'fulfillment'], $summary['warehouse']);
    }

    public function testReceiverAndZipAreKeptForTheScanResult(): void
    {
        $summary = MercadoLivreShipmentSummary::fromRemote('1', [
            'status' => 'ready_to_ship',
            'receiver_address' => ['receiver_name' => ' Maria Souza ', 'zip_code' => '07010-000'],
        ]);
        self::assertSame('Maria Souza', $summary['receiver_name']);
        self::assertSame('07010-000', $summary['zip_code']);

        $newer = MercadoLivreShipmentSummary::fromRemote('1', [
            'destination' => ['receiver_name' => 'João', 'shipping_address' => ['zip_code' => '01310100']],
        ]);
        self::assertSame('João', $newer['receiver_name']);
        self::assertSame('01310100', $newer['zip_code']);

        // A refresh without the address keeps what was stored.
        $kept = MercadoLivreShipmentSummary::fromRemote('1', ['status' => 'shipped'], $summary);
        self::assertSame('Maria Souza', $kept['receiver_name']);
        self::assertSame('07010-000', $kept['zip_code']);
    }

    public function testReleasedAtIsSetOnlyWhenTheReleaseWasSeen(): void
    {
        $ready = ['status' => 'ready_to_ship', 'substatus' => 'ready_to_print', 'logistic' => ['type' => 'self_service']];
        $printed = ['status' => 'ready_to_ship', 'substatus' => 'printed', 'logistic' => ['type' => 'self_service']];

        $seen = MercadoLivreShipmentSummary::fromRemote('1', $ready, []);
        self::assertNotEmpty($seen['released_at']);
        // The label cache made Mercado Livre flip to printed: the mark stays.
        $later = MercadoLivreShipmentSummary::fromRemote('1', $printed, $seen);
        self::assertSame($seen['released_at'], $later['released_at']);
        // Waiting for the invoice, then released straight to printed: the transition counts.
        $waiting = MercadoLivreShipmentSummary::fromRemote('1', ['status' => 'ready_to_ship', 'substatus' => 'invoice_pending', 'logistic' => ['type' => 'self_service']], []);
        self::assertArrayNotHasKey('released_at', $waiting);
        self::assertNotEmpty(MercadoLivreShipmentSummary::fromRemote('1', $printed, $waiting)['released_at']);
        // First seen already printed (printed elsewhere), or a Mercado Livre read that failed: no mark.
        self::assertArrayNotHasKey('released_at', MercadoLivreShipmentSummary::fromRemote('1', $printed, []));
        self::assertArrayNotHasKey('released_at', MercadoLivreShipmentSummary::fromRemote('1', null, $waiting));
    }

    public function testPackedListKeepsEarlierDayShipmentsStillWaitingToLeave(): void
    {
        $today = '2026-12-29';
        self::assertTrue(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-29 14:26:34', 'ready_to_ship', $today));
        self::assertTrue(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-28 23:23:47', 'ready_to_ship', $today));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-28 23:23:47', 'shipped', $today));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-28 23:23:47', 'cancelled', $today));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(false, null, 'ready_to_ship', $today));
    }

    public function testPackedListDropsParcelsThatLeftEvenWhenPackedToday(): void
    {
        $today = '2026-12-29';
        // CON-1814: handed over at the agency, collected, shipped or delivered leaves "Embalados".
        self::assertTrue(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-28 23:23:47', 'ready_to_ship', $today, 'printed'));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-28 23:23:47', 'ready_to_ship', $today, 'dropped_off'));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-29 10:00:00', 'ready_to_ship', $today, 'picked_up'));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-29 11:37:19', 'shipped', $today, 'out_for_delivery'));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-29 11:37:19', 'delivered', $today));
        self::assertFalse(MercadoLivreShipmentSummary::onPackedList(true, '2026-12-29 11:37:19', 'cancelled', $today));
    }

    public function testHasLeftCoversAgencyCarrierShippedAndDelivered(): void
    {
        foreach ([['shipped', 'out_for_delivery'], ['delivered', null], ['not_delivered', null], ['ready_to_ship', 'dropped_off'], ['ready_to_ship', 'picked_up'], ['ready_to_ship', 'in_hub'], ['ready_to_ship', 'in_warehouse']] as [$status, $substatus]) {
            self::assertTrue(MercadoLivreShipmentSummary::hasLeft($status, $substatus), $status . '/' . $substatus);
        }
        foreach ([['ready_to_ship', 'printed'], ['ready_to_ship', 'ready_to_print'], ['ready_to_ship', 'invoice_pending'], ['pending', null], ['cancelled', null], [null, null]] as [$status, $substatus]) {
            self::assertFalse(MercadoLivreShipmentSummary::hasLeft($status, $substatus), (string) $status . '/' . $substatus);
        }
    }

    public function testLeftTodayIsAParcelPackedTodayThatAlreadyLeft(): void
    {
        $today = '2026-12-29';
        // CON-1814: the Flex parcels the driver collected today keep their label (reprint), off "Embalados".
        self::assertTrue(MercadoLivreShipmentSummary::leftToday(['status' => 'shipped', 'packed_at' => '2026-12-29 11:37:19'], $today));
        self::assertTrue(MercadoLivreShipmentSummary::leftToday(['status' => 'delivered', 'packed_at' => '2026-12-29 08:00:00'], $today));
        self::assertFalse(MercadoLivreShipmentSummary::leftToday(['status' => 'shipped', 'packed_at' => '2026-12-28 11:35:28'], $today));
        self::assertFalse(MercadoLivreShipmentSummary::leftToday(['status' => 'cancelled', 'packed_at' => '2026-12-29 11:37:19'], $today));
        self::assertFalse(MercadoLivreShipmentSummary::leftToday(['status' => 'ready_to_ship', 'packed_at' => '2026-12-29 11:37:19'], $today));
        self::assertFalse(MercadoLivreShipmentSummary::leftToday(['status' => 'shipped'], $today));
    }

    /** api-platform-integration#694: agency shipments carry no handling limit; "Despachar até" comes from /sla. */
    public function testAgencyShipmentTakesTheSlaExpectedDate(): void
    {
        $remote = [
            'status' => 'ready_to_ship',
            'substatus' => 'printed',
            'logistic' => ['mode' => 'me2', 'type' => 'xd_drop_off'],
            'lead_time' => ['estimated_delivery_time' => ['date' => '2027-01-02T00:00:00.000-03:00']],
        ];
        $summary = MercadoLivreShipmentSummary::fromRemote('48949466472', $remote);
        self::assertNull($summary['handling_limit']);
        self::assertTrue(MercadoLivreShipmentSummary::needsSla($summary));

        $summary = MercadoLivreShipmentSummary::withSla($summary, ['status' => 'on_time', 'expected_date' => '2026-12-29T19:00:00-03:00']);
        self::assertSame('2026-12-29T19:00:00-03:00', $summary['handling_limit']);
        self::assertFalse(MercadoLivreShipmentSummary::needsSla($summary));

        // Kept on the next sync, without reading /sla again.
        $again = MercadoLivreShipmentSummary::fromRemote('48949466472', $remote, $summary);
        self::assertSame('2026-12-29T19:00:00-03:00', $again['handling_limit']);
        self::assertFalse(MercadoLivreShipmentSummary::needsSla($again));
    }

    public function testSlaIsReadOnlyForShipmentsTheSellerStillHandsOver(): void
    {
        foreach (['xd_drop_off', 'cross_docking', 'drop_off'] as $type) {
            self::assertTrue(MercadoLivreShipmentSummary::needsSla(['logistic_type' => $type, 'status' => 'ready_to_ship', 'handling_limit' => null]), $type);
        }
        self::assertFalse(MercadoLivreShipmentSummary::needsSla(['logistic_type' => 'fulfillment', 'status' => 'ready_to_ship']));
        self::assertFalse(MercadoLivreShipmentSummary::needsSla(['logistic_type' => 'self_service', 'status' => 'ready_to_ship']));
        self::assertFalse(MercadoLivreShipmentSummary::needsSla(['logistic_type' => 'xd_drop_off', 'status' => 'shipped']));
        self::assertFalse(MercadoLivreShipmentSummary::needsSla(['logistic_type' => 'xd_drop_off', 'status' => 'ready_to_ship', 'handling_limit' => '2026-12-30T12:00:00-03:00']));
    }

    public function testSlaWithoutExpectedDateKeepsTheSummary(): void
    {
        $summary = ['logistic_type' => 'xd_drop_off', 'status' => 'ready_to_ship', 'handling_limit' => null];
        self::assertSame($summary, MercadoLivreShipmentSummary::withSla($summary, null));
        self::assertSame($summary, MercadoLivreShipmentSummary::withSla($summary, ['status' => 404, 'error' => 'not_found']));
        self::assertSame($summary, MercadoLivreShipmentSummary::withSla($summary, ['expected_date' => 'not a date']));
    }
}
