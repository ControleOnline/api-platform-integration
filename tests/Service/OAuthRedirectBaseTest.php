<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\OAuthRedirectBase;
use PHPUnit\Framework\TestCase;

final class OAuthRedirectBaseTest extends TestCase
{
    private const VARS = ['OAUTH_REDIRECT_BASE', 'OAUTH_SHOPEE_REDIRECT_BASE'];

    protected function tearDown(): void
    {
        foreach (self::VARS as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    public function testFallsBackToTheHostThatBuiltTheLink(): void
    {
        self::assertSame('https://api.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com/', 'OAUTH_SHOPEE_REDIRECT_BASE'));
    }

    public function testProviderVariableWinsOverTheGlobalOne(): void
    {
        $_ENV['OAUTH_REDIRECT_BASE'] = 'https://global.example.com';
        $_ENV['OAUTH_SHOPEE_REDIRECT_BASE'] = 'https://auth.controleonline.com/';

        self::assertSame('https://auth.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com', 'OAUTH_SHOPEE_REDIRECT_BASE'));
        self::assertSame('https://global.example.com', OAuthRedirectBase::resolve('https://api.controleonline.com'));
    }

    public function testProviderVariableDoesNotMoveOtherProviders(): void
    {
        $_ENV['OAUTH_SHOPEE_REDIRECT_BASE'] = 'https://auth.controleonline.com';

        self::assertSame('https://api.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com'));
    }

    public function testInvalidProviderVariableIsIgnored(): void
    {
        $_ENV['OAUTH_REDIRECT_BASE'] = 'https://global.example.com';
        foreach (['ftp://auth.controleonline.com', 'https://user:pass@auth.controleonline.com', 'not a url'] as $value) {
            $_ENV['OAUTH_SHOPEE_REDIRECT_BASE'] = $value;
            self::assertSame('https://global.example.com', OAuthRedirectBase::resolve('https://api.controleonline.com', 'OAUTH_SHOPEE_REDIRECT_BASE'));
        }
    }
}
