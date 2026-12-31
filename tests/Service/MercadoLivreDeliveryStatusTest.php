<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreDeliveryStatus;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use PHPUnit\Framework\TestCase;

/** "Entregas de hoje" of the picking display (CON-1814, api-platform-integration#691). */
class MercadoLivreDeliveryStatusTest extends TestCase
{
    private const TODAY = '2026-12-29';

    private static function flex(string $status, string $substatus = '', array $extra = []): array
    {
        return ['id' => '48840847318', 'logistic_type' => 'self_service', 'status' => $status, 'substatus' => $substatus] + $extra;
    }

    public function testFlexJourneyLabelsInPortuguese(): void
    {
        self::assertSame('Etiqueta impressa', MercadoLivreDeliveryStatus::describe(self::flex('ready_to_ship', 'printed'))['label']);
        self::assertSame('Embalado · aguardando coleta', MercadoLivreDeliveryStatus::describe(self::flex('ready_to_ship', 'printed'), true)['label']);
        self::assertSame('Aguardando coleta', MercadoLivreDeliveryStatus::describe(self::flex('ready_to_ship', 'ready_for_pickup'))['label']);
        self::assertSame('Coletado', MercadoLivreDeliveryStatus::describe(self::flex('ready_to_ship', 'picked_up'))['label']);
        self::assertSame('Coletado · a caminho', MercadoLivreDeliveryStatus::describe(self::flex('shipped'))['label']);
        self::assertSame(['key' => 'on_route', 'label' => 'Em rota de entrega'], MercadoLivreDeliveryStatus::describe(self::flex('shipped', 'out_for_delivery')));
        self::assertSame('Chegando ao comprador', MercadoLivreDeliveryStatus::describe(self::flex('shipped', 'at_the_door'))['label']);
        self::assertSame('Tentativa de entrega sem sucesso', MercadoLivreDeliveryStatus::describe(self::flex('shipped', 'receiver_absent'))['label']);
        // Status wins over a substatus left over from the previous step (seen in production: delivered + out_for_delivery).
        self::assertSame(['key' => 'delivered', 'label' => 'Entregue'], MercadoLivreDeliveryStatus::describe(self::flex('delivered', 'out_for_delivery')));
        self::assertSame('Não entregue', MercadoLivreDeliveryStatus::describe(self::flex('not_delivered'))['label']);
    }

    public function testAgencyAndPreparationLabels(): void
    {
        $agency = ['logistic_type' => 'xd_drop_off'];
        self::assertSame('Postado na agência', MercadoLivreDeliveryStatus::describe($agency + ['status' => 'ready_to_ship', 'substatus' => 'dropped_off'])['label']);
        self::assertSame('No centro do Mercado Livre', MercadoLivreDeliveryStatus::describe($agency + ['status' => 'ready_to_ship', 'substatus' => 'in_hub'])['label']);
        self::assertSame('Aguardando NF-e', MercadoLivreDeliveryStatus::describe($agency + ['status' => 'ready_to_ship', 'substatus' => 'invoice_pending'])['label']);
        self::assertSame('Em preparação', MercadoLivreDeliveryStatus::describe($agency + ['status' => 'pending', 'substatus' => 'buffered'])['label']);
        self::assertSame('Pronto para envio', MercadoLivreDeliveryStatus::describe($agency + ['status' => 'ready_to_ship', 'substatus' => 'something_new'])['label']);
    }

    public function testDeliveredAndCancelledLeaveTheList(): void
    {
        $today = ['delivery_date' => self::TODAY . 'T18:00:00.000-03:00'];
        self::assertTrue(MercadoLivreDeliveryStatus::onList(self::flex('shipped', 'out_for_delivery', $today), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('delivered', '', $today), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('cancelled', '', $today), self::TODAY));
    }

    public function testNotDeliveredYetStaysOnTheList(): void
    {
        // Left yesterday and still on the way: stays until Mercado Livre says delivered.
        self::assertTrue(MercadoLivreDeliveryStatus::onList(self::flex('shipped', '', ['handling_limit' => '2026-12-28T13:00:00.000-03:00']), self::TODAY));
        // Collected at the agency, no date stored yet.
        self::assertTrue(MercadoLivreDeliveryStatus::onList(['logistic_type' => 'xd_drop_off', 'status' => 'ready_to_ship', 'substatus' => 'dropped_off'], self::TODAY));
    }

    public function testStillOnTheBenchOnlyWhenDueTodayOrOverdue(): void
    {
        self::assertTrue(MercadoLivreDeliveryStatus::onList(self::flex('ready_to_ship', 'printed', ['handling_limit' => self::TODAY . 'T13:00:00.000-03:00']), self::TODAY));
        self::assertTrue(MercadoLivreDeliveryStatus::onList(self::flex('ready_to_ship', 'printed', ['handling_limit' => '2026-12-27T13:00:00.000-03:00']), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('ready_to_ship', 'printed', ['handling_limit' => '2026-12-30T13:00:00.000-03:00']), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('ready_to_ship', 'printed'), self::TODAY));
        // The estimated delivery date wins over the dispatch limit.
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('ready_to_ship', 'printed', [
            'handling_limit' => self::TODAY . 'T13:00:00.000-03:00',
            'delivery_date' => '2026-12-31T18:00:00.000-03:00',
        ]), self::TODAY));
    }

    public function testFailedDeliveryOnlyOnItsDayAndFullNever(): void
    {
        self::assertTrue(MercadoLivreDeliveryStatus::onList(self::flex('not_delivered', '', ['delivery_date' => self::TODAY]), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(self::flex('not_delivered', '', ['delivery_date' => '2026-12-26']), self::TODAY));
        self::assertFalse(MercadoLivreDeliveryStatus::onList(['logistic_type' => 'fulfillment', 'status' => 'shipped', 'delivery_date' => self::TODAY], self::TODAY));
    }

    public function testRealtimeEventOnlyWhenTheStatusChanged(): void
    {
        $collected = self::flex('ready_to_ship', 'picked_up');
        $onRoute = self::flex('shipped', 'out_for_delivery');
        self::assertTrue(MercadoLivreDeliveryStatus::changed($collected, $onRoute));
        self::assertTrue(MercadoLivreDeliveryStatus::changed(self::flex('shipped', ''), $onRoute));
        self::assertFalse(MercadoLivreDeliveryStatus::changed($onRoute, $onRoute + ['synced_at' => '2026-12-29 18:00:00']));

        $event = MercadoLivreDeliveryStatus::realtimeEvent(7, [74660, '74661'], $onRoute);
        self::assertSame('orders', $event['store']);
        self::assertSame('marketplace.shipment.updated', $event['event']);
        self::assertSame(7, $event['company']);
        self::assertSame([74660, 74661], $event['order_ids']);
        self::assertSame('48840847318', $event['shipment_id']);
        self::assertSame('on_route', $event['delivery_status']);
        self::assertSame('Em rota de entrega', $event['delivery_label']);
        self::assertFalse($event['closed']);
        self::assertTrue(MercadoLivreDeliveryStatus::realtimeEvent(7, [1], self::flex('delivered'))['closed']);
    }

    public function testSummaryKeepsDeliveryDateAndClearsAnOldSubstatus(): void
    {
        $current = ['status' => 'shipped', 'substatus' => 'out_for_delivery', 'logistic_type' => 'self_service'];
        $summary = MercadoLivreShipmentSummary::fromRemote('1', [
            'status' => 'delivered',
            'substatus' => null,
            'lead_time' => ['estimated_delivery_time' => ['date' => '2026-12-29T18:00:00.000-03:00']],
        ], $current);
        self::assertSame('delivered', $summary['status']);
        self::assertSame('', $summary['substatus']);
        self::assertSame('2026-12-29T18:00:00.000-03:00', $summary['delivery_date']);
        self::assertSame('2026-12-29', MercadoLivreDeliveryStatus::deliveryDay($summary));

        // An answer without the field keeps what was stored.
        $kept = MercadoLivreShipmentSummary::fromRemote('1', ['status' => 'shipped'], $current + ['delivery_date' => '2026-12-30']);
        self::assertSame('out_for_delivery', $kept['substatus']);
        self::assertSame('2026-12-30', $kept['delivery_date']);
    }
}
