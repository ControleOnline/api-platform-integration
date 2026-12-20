<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\OAuthReturnUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthReturnUrlGuardTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function openRedirectPayloads(): iterable
    {
        yield 'backslash' => ["/\\evil.com"];
        yield 'tab' => ["/\t/evil.com"];
        yield 'newline' => ["/\n/evil.com"];
        yield 'protocol relative' => ['//evil.com'];
        yield 'foreign absolute' => ['https://evil.com/integrations-page'];
        yield 'userinfo trick' => ['https://app.example@evil.com/'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'app domain as userinfo' => ['https://evil.com\\@app.example/'];
    }

    #[DataProvider('openRedirectPayloads')]
    public function testOpenRedirectPayloadsFallBackToIntegrationsPage(string $url): void
    {
        self::assertFalse(OAuthReturnUrlGuard::isAllowed($url, 'app.example'));
        self::assertSame(OAuthReturnUrlGuard::FALLBACK, OAuthReturnUrlGuard::resolve($url, 'app.example'));
    }

    public function testRelativePathAndAppDomainAreKept(): void
    {
        self::assertSame('/integrations-page?x=1', OAuthReturnUrlGuard::resolve('/integrations-page?x=1', 'app.example'));
        self::assertSame('https://APP.example/integrations', OAuthReturnUrlGuard::resolve('https://APP.example/integrations', 'app.example'));
    }

    public function testAbsoluteUrlWithoutAppDomainIsRejected(): void
    {
        self::assertSame(OAuthReturnUrlGuard::FALLBACK, OAuthReturnUrlGuard::resolve('https://app.example/x', ''));
        self::assertSame(OAuthReturnUrlGuard::FALLBACK, OAuthReturnUrlGuard::resolve('', 'app.example'));
    }
}
