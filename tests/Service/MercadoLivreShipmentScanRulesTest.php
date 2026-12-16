<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use PHPUnit\Framework\TestCase;

/** Rules of the conference scan and of the labels that are not released yet (api-platform-integration#239). */
class MercadoLivreShipmentScanRulesTest extends TestCase
{
    public function testCancelledShipmentIsBlocked(): void
    {
        self::assertSame('cancelled', MercadoLivreShipmentSummary::scanBlockReason(['status' => 'cancelled', 'substatus' => 'ready_to_print']));
    }

    public function testCancelledOrderIsBlockedEvenWhenTheShipmentSummaryIsStale(): void
    {
        self::assertSame('cancelled', MercadoLivreShipmentSummary::scanBlockReason(['status' => 'ready_to_ship', 'substatus' => 'printed'], true));
    }

    public function testParcelThatAlreadyLeftIsBlocked(): void
    {
        foreach (['shipped', 'delivered', 'not_delivered'] as $status) {
            self::assertSame('already_shipped', MercadoLivreShipmentSummary::scanBlockReason(['status' => $status]));
        }
    }

    public function testReadyToShipCanBePacked(): void
    {
        self::assertNull(MercadoLivreShipmentSummary::scanBlockReason(['status' => 'ready_to_ship', 'substatus' => 'printed']));
        self::assertNull(MercadoLivreShipmentSummary::scanBlockReason(['status' => 'ready_to_ship', 'substatus' => 'ready_to_print']));
    }

    public function testWaitingForInvoice(): void
    {
        self::assertSame('invoice_pending', MercadoLivreShipmentSummary::waitingReason([
            'logistic_type' => 'xd_drop_off', 'status' => 'ready_to_ship', 'substatus' => 'invoice_pending',
        ]));
    }

    public function testBufferedByMercadoLivre(): void
    {
        self::assertSame('buffered', MercadoLivreShipmentSummary::waitingReason([
            'logistic_type' => 'xd_drop_off', 'status' => 'pending', 'substatus' => 'buffered',
        ]));
    }

    public function testPrintableFullAndFinalShipmentsAreNotWaiting(): void
    {
        self::assertNull(MercadoLivreShipmentSummary::waitingReason(['logistic_type' => 'self_service', 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print']));
        self::assertNull(MercadoLivreShipmentSummary::waitingReason(['logistic_type' => 'fulfillment', 'status' => 'pending', 'substatus' => 'buffered']));
        self::assertNull(MercadoLivreShipmentSummary::waitingReason(['logistic_type' => 'self_service', 'status' => 'delivered']));
    }

    public function testStaleSummary(): void
    {
        $now = strtotime('2026-12-16 12:00:00');
        self::assertTrue(MercadoLivreShipmentSummary::isStale([], 300, $now));
        self::assertTrue(MercadoLivreShipmentSummary::isStale(['synced_at' => '2026-12-16 11:54:59'], 300, $now));
        self::assertFalse(MercadoLivreShipmentSummary::isStale(['synced_at' => '2026-12-16 11:56:00'], 300, $now));
    }

    public function testWithoutDanfeEveryNonFlexShipmentIsRequestedAlone(): void
    {
        $flexA = ['shipment' => ['id' => '1', 'logistic_type' => 'self_service']];
        $flexB = ['shipment' => ['id' => '2', 'logistic_type' => 'self_service']];
        $agencyA = ['shipment' => ['id' => '3', 'logistic_type' => 'xd_drop_off']];
        $agencyB = ['shipment' => ['id' => '4', 'logistic_type' => 'xd_drop_off']];

        self::assertSame(
            [[$flexA, $flexB], [$agencyA], [$agencyB]],
            MercadoLivreShipmentSummary::labelBatches([$flexA, $agencyA, $flexB, $agencyB], 50, true)
        );
        self::assertSame(
            [[$flexA, $agencyA, $flexB, $agencyB]],
            MercadoLivreShipmentSummary::labelBatches([$flexA, $agencyA, $flexB, $agencyB], 50, false)
        );
    }

    public function testZplKeepsOnlyTheLabelBlock(): void
    {
        self::assertSame('^XA^FDLABEL^FS^XZ', MercadoLivreShipmentSummary::firstZplLabel("^XA^FDLABEL^FS^XZ\n^XA^FDDANFE^FS^XZ"));
        self::assertSame('sem zpl', MercadoLivreShipmentSummary::firstZplLabel('sem zpl'));
    }
}
