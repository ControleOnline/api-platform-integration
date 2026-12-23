<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreLabelAutoPrint as A;
use PHPUnit\Framework\TestCase;

/** Selection rules of the automatic shipping-label print. */
final class MercadoLivreLabelAutoPrintTest extends TestCase
{
    private function shipment(array $over = []): array
    {
        return $over + ['logistic_type' => 'self_service', 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print', 'printed_at' => null];
    }

    public function testFlexAndAgencyPrint(): void
    {
        foreach (['self_service', 'xd_drop_off', 'cross_docking', 'drop_off'] as $type) {
            self::assertTrue(A::shouldPrint($this->shipment(['logistic_type' => $type])), $type);
        }
    }

    public function testFulfillmentNeverPrints(): void
    {
        self::assertFalse(A::shouldPrint($this->shipment(['logistic_type' => 'fulfillment'])));
    }

    public function testOnlyUnprintedAndReleasedLabelsPrint(): void
    {
        self::assertFalse(A::shouldPrint($this->shipment(['printed_at' => '2026-12-23 10:00:00'])));
        self::assertFalse(A::shouldPrint($this->shipment(['substatus' => 'printed'])));
        self::assertFalse(A::shouldPrint($this->shipment(['substatus' => 'invoice_pending'])));
        self::assertFalse(A::shouldPrint($this->shipment(['status' => 'pending'])));
    }

    public function testOnlyDisplayDevicesWithToggleAndPrinterAreTargets(): void
    {
        $rows = [
            ['type' => 'DISPLAY', 'configs' => ['display-auto-print-product' => '1', 'printer' => 'AA:BB']],
            ['type' => 'display', 'configs' => ['display-auto-print-product' => 1, 'printer' => 'AA:BB']],
            ['type' => 'DISPLAY', 'configs' => ['display-auto-print-product' => '0', 'printer' => 'CC:DD']],
            ['type' => 'DISPLAY', 'configs' => ['display-auto-print-product' => '1', 'printer' => '']],
            ['type' => 'DISPLAY', 'configs' => ['display-auto-print-product' => '1']],
            ['type' => 'MANAGER', 'configs' => ['display-auto-print-product' => '1', 'printer' => 'EE:FF']],
            ['type' => 'DISPLAY', 'configs' => ['display-auto-print-product' => 'true', 'printer' => 'GG:HH']],
        ];
        self::assertSame(['AA:BB', 'GG:HH'], A::printers($rows));
        self::assertSame([], A::printers([]));
    }
}
