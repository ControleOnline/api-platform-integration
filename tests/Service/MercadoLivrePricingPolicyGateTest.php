<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationService as Pricing;
use PHPUnit\Framework\TestCase;

/** The raise outside the catalog is only applied when the company saved its own rule (api-platform-products#72). */
class MercadoLivrePricingPolicyGateTest extends TestCase
{
    public function testOutsideCatalogRuleMustBeExplicit(): void
    {
        self::assertFalse(Pricing::companyHasOutsideCatalogRule(null));
        self::assertFalse(Pricing::companyHasOutsideCatalogRule(''));
        self::assertFalse(Pricing::companyHasOutsideCatalogRule('{"strategy":"match"}'));
        self::assertFalse(Pricing::companyHasOutsideCatalogRule(['outsideCatalog' => ['enabled' => true]]));
        self::assertTrue(Pricing::companyHasOutsideCatalogRule('{"outsideCatalog":{"abovePct":8}}'));
        self::assertTrue(Pricing::companyHasOutsideCatalogRule(['outsideCatalog' => ['abovePct' => 0]]));
    }
}
