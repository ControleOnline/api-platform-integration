<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationService as Pricing;
use PHPUnit\Framework\TestCase;

class MercadoLivrePricingPriceEnabledTest extends TestCase
{
    public function testPriceSwitch(): void
    {
        foreach ([null, '', '1', 'true', '"1"'] as $value) {
            $this->assertTrue(Pricing::priceEnabled($value), var_export($value, true));
        }
        foreach (['0', '"0"', 'false', 'off', 'no', false, 0] as $value) {
            $this->assertFalse(Pricing::priceEnabled($value), var_export($value, true));
        }
    }
}
