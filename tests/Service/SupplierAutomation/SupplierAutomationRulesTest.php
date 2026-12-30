<?php

namespace ControleOnline\Tests\Service\SupplierAutomation;

use ControleOnline\Service\SupplierAutomation\SupplierAutomationRules as R;
use PHPUnit\Framework\TestCase;

/** ui-providers#14: per-supplier activation of price sources. Pure rules, no database. */
class SupplierAutomationRulesTest extends TestCase
{
    public function testWhatsappRequiresAValidNumberAndNormalizesIt(): void
    {
        foreach ([null, '', '123', 'abc'] as $bad) {
            try {
                R::activate([], 7, R::WHATSAPP, $bad);
                self::fail('number accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('whatsapp_number_required', $e->getMessage());
            }
        }
        $map = R::activate([], 7, R::WHATSAPP, '(11) 99785-7562');
        self::assertSame('5511997857562', $map['7']['whatsapp']['whatsapp_number']);
        self::assertSame(R::DEFAULT_SESSION, $map['7']['whatsapp']['session']);
        self::assertSame('5511997857562', R::normalizeNumber('+55 11 99785-7562'));
        self::assertSame('company-2', R::activate([], 7, R::WHATSAPP, '11997857562', 'company-2')['7']['whatsapp']['session']);
    }

    public function testComprasParaguaiNeedsNoNumberAndUnknownSourceIsRejected(): void
    {
        $map = R::activate([], 7, R::COMPRAS_PARAGUAI);
        self::assertTrue($map['7']['comprasparaguai']['enabled']);
        self::assertArrayNotHasKey('whatsapp_number', $map['7']['comprasparaguai']);
        $this->expectException(\InvalidArgumentException::class);
        R::activate([], 7, 'nope');
    }

    public function testDeactivateKeepsTheNumberAndStatusReflectsEachSupplierOnly(): void
    {
        $map = R::activate([], 7, R::WHATSAPP, '11997857562');
        $map = R::activate($map, 8, R::COMPRAS_PARAGUAI);
        $map = R::deactivate($map, 7, R::WHATSAPP);
        $status = array_column(R::status($map, 7), null, 'key');
        self::assertFalse($status['whatsapp']['connected']);
        self::assertSame('inactive', $status['whatsapp']['status']);
        self::assertSame('5511997857562', $status['whatsapp']['whatsapp_number']);
        self::assertFalse($status['comprasparaguai']['connected']);
        self::assertTrue(array_column(R::status($map, 8), null, 'key')['comprasparaguai']['connected']);
        self::assertSame([8], R::activeSuppliers($map, R::COMPRAS_PARAGUAI));
        self::assertSame([], R::activeSuppliers($map, R::WHATSAPP));
    }

    public function testComprasParaguaiCompanyRoutineFollowsTheSuppliers(): void
    {
        $on = R::comprasParaguaiSettings(['interval_days' => 3], true);
        self::assertTrue($on['enabled']);
        self::assertSame(['perfume'], $on['categories']);
        self::assertSame(3, $on['interval_days']);
        $kept = R::comprasParaguaiSettings(['categories' => ['caixa-de-som'], 'enabled' => true], true);
        self::assertSame(['caixa-de-som'], $kept['categories']);
        self::assertFalse(R::comprasParaguaiSettings($kept, false)['enabled']);
    }
}
