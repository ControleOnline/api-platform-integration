<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\Order;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentOrders;
use PHPUnit\Framework\TestCase;

if (!class_exists(Order::class)) {
    require_once __DIR__ . '/../Support/OrderStub.php';
}

class MercadoLivreShipmentOrdersTest extends TestCase
{
    public function testIdsKeepTheCartOrder(): void
    {
        self::assertSame([74600, 74649], MercadoLivreShipmentOrders::ids([$this->order(74600), $this->order(74649)]));
        self::assertSame([], MercadoLivreShipmentOrders::ids([]));
    }

    /** A cart matches the printed line when any of its orders is wanted, not only the first one. */
    public function testHasAnyMatchesEveryOrderOfTheCart(): void
    {
        $cart = [$this->order(74600), $this->order(74649)];

        self::assertTrue(MercadoLivreShipmentOrders::hasAny($cart, array_flip([74649])));
        self::assertFalse(MercadoLivreShipmentOrders::hasAny($cart, array_flip([1])));
        self::assertFalse(MercadoLivreShipmentOrders::hasAny($cart, []));
    }

    private function order(int $id): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn($id);

        return $order;
    }
}
