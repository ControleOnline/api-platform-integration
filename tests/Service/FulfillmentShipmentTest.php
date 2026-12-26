<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Fulfillment\FulfillmentShipment as F;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Rules of the fulfillment shipments screen (ui-logistic#59): marketplaces, stages, items and the grouping of receipts. */
final class FulfillmentShipmentTest extends TestCase
{
    public function testOnlyMercadoLivreIsAvailableAndTheOthersAreComingSoon(): void
    {
        $byKey = array_column(F::marketplaces(), null, 'key');
        self::assertSame(['mercadolivre', 'amazon', 'magalu', 'shopee'], array_keys($byKey));
        self::assertSame('available', $byKey['mercadolivre']['status']);
        foreach (['amazon', 'magalu', 'shopee'] as $key) {
            self::assertSame('coming_soon', $byKey[$key]['status']);
            self::assertNull($byKey[$key]['panel_url']);
        }
        self::assertSame('mercadolivre', F::marketplace(' MercadoLivre '));
        self::assertNull(F::marketplace('ebay'));
        self::assertTrue(F::isAvailable('mercadolivre'));
        self::assertFalse(F::isAvailable('amazon'));
    }

    public function testBucketsSplitInProgressFromProcessed(): void
    {
        self::assertSame(['created', 'preparing', 'awaiting_pickup', 'in_transit', 'awaiting_receipt'], F::stagesOf(F::BUCKET_IN_PROGRESS));
        self::assertSame(['received', 'received_with_divergence', 'canceled'], F::stagesOf(F::BUCKET_PROCESSED));
        self::assertSame('processed', F::bucket('received'));
        self::assertSame('in_progress', F::bucket('in_transit'));
    }

    public function testNormalizeItemsAcceptsOneLinePerProduct(): void
    {
        $r = F::normalizeItems([['product_id' => 5, 'quantity' => 10], ['product_id' => '6', 'quantity' => '2', 'out_inventory_id' => 3]]);
        self::assertTrue($r['ok']);
        self::assertSame([['product_id' => 5, 'quantity' => 10, 'out_inventory_id' => null], ['product_id' => 6, 'quantity' => 2, 'out_inventory_id' => 3]], $r['items']);
    }

    #[DataProvider("badItems")]
    public function testNormalizeItemsRejects(mixed $raw, string $error): void
    {
        $r = F::normalizeItems($raw);
        self::assertFalse($r['ok']);
        self::assertSame($error, $r['error']);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badItems(): iterable
    {
        yield 'empty' => [[], 'items_required'];
        yield 'not a list' => [['a' => ['product_id' => 1, 'quantity' => 1]], 'items_required'];
        yield 'zero quantity' => [[['product_id' => 1, 'quantity' => 0]], 'invalid_item'];
        yield 'fraction' => [[['product_id' => 1, 'quantity' => 1.5]], 'invalid_item'];
        yield 'negative' => [[['product_id' => 1, 'quantity' => -3]], 'invalid_item'];
        yield 'no product' => [[['quantity' => 3]], 'invalid_item'];
        yield 'huge' => [[['product_id' => 1, 'quantity' => 99999999]], 'invalid_item'];
        yield 'duplicated' => [[['product_id' => 1, 'quantity' => 1], ['product_id' => 1, 'quantity' => 2]], 'duplicated_item'];
        yield 'too many' => [array_map(static fn (int $i): array => ['product_id' => $i, 'quantity' => 1], range(1, 201)), 'too_many_items'];
    }

    public function testStageFollowsTheFlow(): void
    {
        self::assertTrue(F::canMove('created', 'in_transit'));
        self::assertTrue(F::canMove('awaiting_receipt', 'received'));
        self::assertFalse(F::canMove('received', 'created'));
        self::assertFalse(F::canMove('canceled', 'received'));
        self::assertFalse(F::canMove('in_transit', 'created'));
        $bad = F::applyStage('received', 'created', [1 => 5], null);
        self::assertFalse($bad['ok']);
        self::assertSame('invalid_transition', $bad['error']);
        self::assertSame('invalid_stage', F::applyStage('created', 'lost', [], null)['error']);
    }

    public function testReceivingWithoutQuantitiesMeansEverythingArrived(): void
    {
        $r = F::applyStage('in_transit', 'received', [1 => 5, 2 => 3], null);
        self::assertSame(['ok' => true, 'stage' => 'received', 'received' => [1 => 5, 2 => 3]], $r);
    }

    public function testReceivingLessBecomesDivergenceAndMissingLinesCountZero(): void
    {
        $r = F::applyStage('awaiting_receipt', 'received', [1 => 5, 2 => 3], [['product_id' => 1, 'quantity' => 4]]);
        self::assertTrue($r['ok']);
        self::assertSame('received_with_divergence', $r['stage']);
        self::assertSame([1 => 4, 2 => 0], $r['received']);
    }

    public function testReceivedMustBelongToTheShipment(): void
    {
        $r = F::applyStage('awaiting_receipt', 'received', [1 => 5], [['product_id' => 9, 'quantity' => 1]]);
        self::assertFalse($r['ok']);
        self::assertSame('invalid_received', $r['error']);
        self::assertSame('invalid_received', F::applyStage('awaiting_receipt', 'received', [1 => 5], [['product_id' => 1, 'quantity' => -1]])['error']);
    }

    public function testCancelKeepsNoReceivedQuantities(): void
    {
        $r = F::applyStage('preparing', 'canceled', [1 => 5], null);
        self::assertSame(['ok' => true, 'stage' => 'canceled', 'received' => []], $r);
    }

    public function testInboundReceiptsAreGroupedByReferenceOrDay(): void
    {
        $op = static fn (string $date, int $delta, array $refs = [], string $type = 'inbound_reception', array $na = []): array => [
            'type' => $type, 'date_created' => $date . 'T10:00:00.000-03:00', 'available_delta' => $delta, 'not_available_delta' => $na, 'references' => $refs,
        ];
        $groups = F::groupInbound([
            ['inventory_id' => 'AAAA1', 'product_id' => 1, 'sku' => 'S1', 'title' => 'P1', 'operations' => [
                $op('2026-11-03', 10, [['type' => 'inbound_id', 'value' => '777']]),
                $op('2026-11-03', 5, [['type' => 'inbound_id', 'value' => '777']], 'inbound_reception', ['damaged' => 2]),
                $op('2026-12-01', 4),
                $op('2026-12-01', -3, [], 'sale_confirmation'),
                $op('2026-12-02', 0),
            ]],
            ['inventory_id' => 'BBBB2', 'product_id' => null, 'sku' => 'S2', 'title' => null, 'operations' => [
                $op('2026-11-03', 8, [['type' => 'inbound_id', 'value' => '777']]),
                $op('2026-12-01', 6),
            ]],
        ]);
        self::assertCount(2, $groups);
        self::assertSame('day:2026-12-01', $groups[0]['key']);
        self::assertSame(10, $groups[0]['units']);
        self::assertNull($groups[0]['reference']);
        self::assertSame('ref:777', $groups[1]['key']);
        self::assertSame('777', $groups[1]['reference']);
        self::assertSame('2026-11-03', $groups[1]['date']);
        self::assertSame(25, $groups[1]['units']);
        self::assertSame([['inventory_id' => 'AAAA1', 'product_id' => 1, 'sku' => 'S1', 'title' => 'P1', 'units' => 17], ['inventory_id' => 'BBBB2', 'product_id' => null, 'sku' => 'S2', 'title' => null, 'units' => 8]], $groups[1]['products']);
    }

    public function testNoReceiptsGivesNoGroups(): void
    {
        self::assertSame([], F::groupInbound([]));
        self::assertSame([], F::groupInbound([['inventory_id' => 'A', 'product_id' => 1, 'sku' => null, 'title' => null, 'operations' => [['type' => 'withdrawal_shipping', 'available_delta' => -1]]]]));
    }

    public function testAwaitingPickupSitsBetweenPreparingAndTransit(): void
    {
        self::assertTrue(F::canMove('preparing', 'awaiting_pickup'));
        self::assertTrue(F::canMove('awaiting_pickup', 'in_transit'));
        self::assertFalse(F::canMove('in_transit', 'awaiting_pickup'));
        self::assertSame('in_progress', F::bucket('awaiting_pickup'));
    }

    public function testLogisticsOfTheRealShipment85049851(): void
    {
        $r = F::normalizeLogistics(['pickup_date' => '2026-12-29', 'destination_center' => 'Centro logístico Perus', 'origin' => 'Guarulhos', 'transport' => 'marketplace_pickup', 'volumes' => 2]);
        self::assertTrue($r['ok']);
        self::assertSame(2, $r['logistics']['volumes']);
        self::assertSame('Centro logístico Perus', $r['logistics']['destination_center']);
        self::assertNull(F::normalizeLogistics(['pickup_date' => ''])['logistics']['pickup_date']);
        self::assertSame('invalid_logistics', F::normalizeLogistics(['pickup_date' => '2026-02-30'])['error']);
        self::assertSame('invalid_logistics', F::normalizeLogistics(['transport' => 'drone'])['error']);
        self::assertSame('invalid_logistics', F::normalizeLogistics(['volumes' => 0])['error']);
        self::assertSame('invalid_logistics', F::normalizeLogistics(['color' => 'red'])['error']);
    }

    public function testTransferInvoiceNeedsAValidAccessKey(): void
    {
        $r = F::normalizeInvoice(['number' => '000123', 'series' => '1', 'key' => '35261212345678000199550010000001231000000019', 'protocol' => '135260000000001', 'issued_at' => '2026-12-28']);
        self::assertTrue($r['ok']);
        self::assertSame('123', $r['invoice']['number']);
        self::assertSame('35261212345678000199550010000001231000000019', $r['invoice']['key']);
        self::assertTrue(F::validAccessKey('35261212345678000199550010000001231000000019'));
        self::assertFalse(F::validAccessKey('35261212345678000199550010000001231000000010'));
        self::assertSame('invalid_invoice', F::normalizeInvoice(['key' => '35261212345678000199550010000001231000000010'])['error']);
        self::assertSame('invalid_invoice', F::normalizeInvoice(['number' => '12a'])['error']);
        self::assertSame('invalid_invoice', F::normalizeInvoice(['xml_file_id' => 'abc'])['error']);
    }

    public function testBoxLabelsAreScannableAndSayWhichBoxTheyAre(): void
    {
        $labels = F::volumeLabels(85049, 2);
        self::assertSame(['FULL-85049-1-2', 'FULL-85049-2-2'], array_column($labels, 'code'));
        self::assertSame('2 de 2', $labels[1]['label']);
        self::assertSame([], F::volumeLabels(85049, null));
        self::assertSame(['shipment_id' => 85049, 'number' => 1, 'total' => 2], F::parseVolumeCode(' full-85049-1-2 '));
        self::assertNull(F::parseVolumeCode('FULL-85049-3-2'));
        self::assertNull(F::parseVolumeCode('85049851'));
        self::assertNull(F::parseVolumeCode(null));
    }
}
