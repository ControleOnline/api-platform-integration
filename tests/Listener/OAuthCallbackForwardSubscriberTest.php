<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Listener;

use ControleOnline\Listener\OAuthCallbackForwardSubscriber;
use ControleOnline\Service\OAuthRedirectBase;
use PHPUnit\Framework\TestCase;

final class OAuthCallbackForwardSubscriberTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['OAUTH_FORWARD_BASE'], $_SERVER['OAUTH_FORWARD_BASE'], $_ENV['OAUTH_REDIRECT_BASE'], $_SERVER['OAUTH_REDIRECT_BASE']);
    }

    public function testDoesNothingWithoutForwardBase(): void
    {
        self::assertNull((new OAuthCallbackForwardSubscriber())->targetFor('auth.controleonline.com', '/oauth/shopee/return', 'state=a'));
    }

    public function testRelaysFullQueryToApi(): void
    {
        $_ENV['OAUTH_FORWARD_BASE'] = 'https://api.controleonline.com/';
        self::assertSame(
            'https://api.controleonline.com/oauth/shopee/return?state=a.b&code=c&shop_id=9',
            (new OAuthCallbackForwardSubscriber())->targetFor('auth.controleonline.com', '/oauth/shopee/return', 'state=a.b&code=c&shop_id=9')
        );
    }

    public function testNeverLoopsToItself(): void
    {
        $_ENV['OAUTH_FORWARD_BASE'] = 'https://api.controleonline.com';
        self::assertNull((new OAuthCallbackForwardSubscriber())->targetFor('api.controleonline.com', '/oauth/amazon/return', 'state=a'));
    }

    public function testPathPattern(): void
    {
        foreach (['shopee', 'amazon', 'mercadolivre', 'linkedin', 'uber', 'google'] as $p) {
            self::assertSame(1, preg_match(OAuthCallbackForwardSubscriber::PATH_PATTERN, "/oauth/$p/return"));
        }
        self::assertSame(0, preg_match(OAuthCallbackForwardSubscriber::PATH_PATTERN, '/oauth/evil/return'));
    }

    public function testRedirectBaseFallbackAndOverride(): void
    {
        self::assertSame('https://api.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com/'));
        $_ENV['OAUTH_REDIRECT_BASE'] = 'javascript:alert(1)';
        self::assertSame('https://api.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com'));
        $_ENV['OAUTH_REDIRECT_BASE'] = 'https://auth.controleonline.com/';
        self::assertSame('https://auth.controleonline.com', OAuthRedirectBase::resolve('https://api.controleonline.com'));
    }
}
