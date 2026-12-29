<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Picking\PickingRecheckRules;
use PHPUnit\Framework\TestCase;

final class PickingRecheckRulesTest extends TestCase
{
    public function testAllowedUnlessTheDisplayTurnsItOff(): void
    {
        self::assertTrue(PickingRecheckRules::isAllowed([]));
        self::assertTrue(PickingRecheckRules::isAllowed(['display-picking-allow-recheck' => '1']));
        self::assertTrue(PickingRecheckRules::isAllowed(['display-picking-allow-recheck' => '']));
        foreach (['0', 0, false, 'false', 'off', 'no'] as $off) {
            self::assertFalse(PickingRecheckRules::isAllowed(['display-picking-allow-recheck' => $off]));
        }
    }

    public function testShipmentStillHereCanBeCheckedAgain(): void
    {
        $label = ['logistic_type' => 'self_service', 'status' => 'ready_to_ship'];

        self::assertNull(PickingRecheckRules::blockReason($label + ['substatus' => 'printed']));
        self::assertNull(PickingRecheckRules::blockReason($label + ['substatus' => 'ready_to_print']));
        self::assertNull(PickingRecheckRules::blockReason($label + ['substatus' => 'invoice_pending']));
    }

    public function testShippedDeliveredCancelledAndGoneAreRefused(): void
    {
        $label = ['logistic_type' => 'self_service'];

        foreach (['shipped', 'delivered', 'not_delivered'] as $status) {
            self::assertSame('already_shipped', PickingRecheckRules::blockReason($label + ['status' => $status]));
        }
        self::assertSame('cancelled', PickingRecheckRules::blockReason($label + ['status' => 'cancelled']));
        self::assertSame('cancelled', PickingRecheckRules::blockReason($label + ['status' => 'ready_to_ship', 'substatus' => 'printed'], true));
        self::assertSame('not_returnable', PickingRecheckRules::blockReason($label + ['status' => 'ready_to_ship', 'substatus' => 'dropped_off']));
    }

    public function testReversalsBringEachItemToZeroOnce(): void
    {
        self::assertSame([10 => -2.0, 12 => -0.5], PickingRecheckRules::reversals([10 => 2.0, 11 => 0.0, 12 => 0.5]));
        self::assertSame([], PickingRecheckRules::reversals([10 => 0.0]));
        self::assertSame([], PickingRecheckRules::reversals([]));
    }
}
