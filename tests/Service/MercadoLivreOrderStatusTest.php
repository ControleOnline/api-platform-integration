<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreOrderStatus as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MercadoLivreOrderStatusTest extends TestCase
{
    #[DataProvider('cases')]
    public function testResolve(string $order, array $shipment, array $expected): void
    {
        self::assertSame($expected, S::resolve($order, $shipment));
    }

    public static function cases(): iterable
    {
        yield 'waiting label' => ['paid', ['status' => 'ready_to_ship', 'substatus' => 'ready_to_print', 'logistic_type' => 'self_service'], S::PAID];
        yield 'label printed' => ['paid', ['status' => 'ready_to_ship', 'substatus' => 'printed', 'logistic_type' => 'xd_drop_off'], S::READY_TO_SHIP];
        yield 'shipped' => ['paid', ['status' => 'shipped', 'logistic_type' => 'cross_docking'], S::SHIPPED];
        yield 'delivered' => ['paid', ['status' => 'delivered', 'logistic_type' => 'self_service'], S::DELIVERED];
        yield 'full waiting in the warehouse is ready to ship, not Full' => ['paid', ['status' => 'ready_to_ship', 'substatus' => 'in_warehouse', 'logistic_type' => 'fulfillment'], S::READY_TO_SHIP];
        yield 'full not yet prepared is still paid' => ['paid', ['status' => 'ready_to_ship', 'substatus' => 'ready_to_print', 'logistic_type' => 'fulfillment'], S::PAID];
        yield 'full shipped is just shipped' => ['paid', ['status' => 'shipped', 'logistic_type' => 'fulfillment'], S::SHIPPED];
        yield 'full delivered' => ['paid', ['status' => 'delivered', 'logistic_type' => 'fulfillment'], S::DELIVERED];
        yield 'not delivered' => ['paid', ['status' => 'not_delivered', 'substatus' => 'delayed'], S::NOT_DELIVERED];
        yield 'returned' => ['paid', ['status' => 'not_delivered', 'substatus' => 'returning_to_sender'], S::RETURNED];
        yield 'cancelled' => ['cancelled', ['status' => 'cancelled'], S::CANCELED];
        yield 'payment pending' => ['payment_required', [], S::WAITING_PAYMENT];
        yield 'paid no shipment' => ['paid', [], S::PAID];
    }
}
