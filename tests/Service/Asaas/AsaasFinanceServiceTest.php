<?php

namespace ControleOnline\Integration\Tests\Service\Asaas;

use ControleOnline\Service\Asaas\AsaasFinanceService;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#599: the same bill found by more than one bank reconciles by its barcode digits. */
class AsaasFinanceServiceTest extends TestCase
{
    public function testBarcodeAndDigitableLineGiveTheSameKey(): void
    {
        self::assertSame(
            AsaasFinanceService::billKey('23793.38128 60000.000003 00000.000400 1 84340000010000'),
            AsaasFinanceService::billKey('23793381286000000000300000000400184340000010000')
        );
    }

    public function testEmptyLineHasNoKey(): void
    {
        self::assertNull(AsaasFinanceService::billKey(''));
        self::assertNull(AsaasFinanceService::billKey(null));
    }
}
