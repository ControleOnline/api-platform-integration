<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePurchaseMatcher as M;
use PHPUnit\Framework\TestCase;

final class MercadoLivrePurchaseMatcherTest extends TestCase
{
    public function testCatalogAndGtinAreHighConfidence(): void
    {
        self::assertSame('catalog', M::match(['catalog_product_id' => 'MLB1'], ['catalog_product_id' => 'MLB1'])['by']);
        $a = ['attributes' => [['id' => 'GTIN', 'value_name' => '07891234567890']]];
        $b = ['variations' => [['attributes' => [['id' => 'GTIN', 'value_name' => '7891234567890']]]]];
        self::assertTrue(M::match($a, $b)['auto']);
        self::assertFalse(M::match(['title' => 'Martelo de borracha 60mm'], ['title' => 'Martelo Borracha 60 mm'])['auto']);
    }

    public function testTitleScore(): void
    {
        self::assertSame(1.0, M::titleScore('Chave Catraca 40 peças', 'chave catraca 40 PECAS'));
        self::assertLessThan(0.5, M::titleScore('Chave catraca', 'Martelo de borracha'));
    }

    public function testUnitCostSplitsShippingByValue(): void
    {
        $lines = [['unit_price' => 10.0, 'quantity' => 2], ['unit_price' => 30.0, 'quantity' => 1]];
        self::assertSame(12.0, M::unitCost(10.0, 2, 10.0, $lines));
        self::assertSame(36.0, M::unitCost(30.0, 1, 10.0, $lines));
        self::assertSame(5.0, M::unitCost(5.0, 3, 0.0, [['unit_price' => 5.0, 'quantity' => 3]]));
        self::assertNull(M::unitCost(5.0, 0, 0.0, []));
    }
}
