<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Marketplace;

use ControleOnline\Service\Marketplace\ChannelStockChoice;
use ControleOnline\Service\Marketplace\PlatformCredential;
use PHPUnit\Framework\TestCase;

final class PlatformCredentialTest extends TestCase
{
    private const KEY = 'OAUTH_TEST_PLATFORM_CREDENTIAL';

    protected function tearDown(): void
    {
        unset($_ENV[self::KEY]);
    }

    public function testPlatformEnvironmentWinsOverCompanyConfig(): void
    {
        $_ENV[self::KEY] = ' platform-value ';

        self::assertSame('platform-value', PlatformCredential::resolve(self::KEY, static fn (): string => 'company-value'));
    }

    public function testCompanyConfigIsOnlyTheFallback(): void
    {
        self::assertSame('company-value', PlatformCredential::resolve(self::KEY, static fn (): string => ' company-value '));
        self::assertSame('', PlatformCredential::resolve(self::KEY, static fn (): string => ''));
    }

    public function testCompanyReaderIsNotCalledWhenEnvironmentIsSet(): void
    {
        $_ENV[self::KEY] = 'platform-value';
        $called = false;
        PlatformCredential::resolve(self::KEY, static function () use (&$called): string {
            $called = true;

            return 'x';
        });

        self::assertFalse($called);
    }

    public function testOnlyOwnWarehousesAreSelectableNeverTheMercadoLivreFull(): void
    {
        $options = ChannelStockChoice::selectable([
            ['id' => '18', 'inventory' => 'Estoque loja', 'type' => 'sales'],
            ['id' => '20', 'inventory' => 'Full Mercado Livre', 'type' => 'fulfillment'],
            ['id' => '21', 'inventory' => null, 'type' => 'sales'],
        ]);

        self::assertSame([['id' => 18, 'name' => 'Estoque loja'], ['id' => 21, 'name' => '#21']], $options);
        self::assertTrue(ChannelStockChoice::isAllowed($options, 18));
        self::assertFalse(ChannelStockChoice::isAllowed($options, 20));
        self::assertFalse(ChannelStockChoice::isAllowed($options, 0));
    }
}
