<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Validates the post-OAuth return_url to block open redirects.
 *
 * Browsers normalise "\" to "/" and strip TAB/CR/LF in http(s) URLs, so
 * "/\evil.com" or "/\t/evil.com" become "//evil.com". Relative paths are only
 * accepted when free of backslashes/control chars and without scheme/host;
 * absolute URLs must point to the tenant app domain over http(s).
 */
final class OAuthReturnUrlGuard
{
    public const FALLBACK = '/integrations-page';

    public static function isAllowed(?string $returnUrl, ?string $appDomain): bool
    {
        $url = (string) $returnUrl;
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//') && !isset($parts['scheme']) && !isset($parts['host']);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $domain = strtolower(trim((string) $appDomain));

        return in_array($scheme, ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && $host !== '' && $host === $domain;
    }

    public static function resolve(?string $returnUrl, ?string $appDomain): string
    {
        return self::isAllowed($returnUrl, $appDomain) ? (string) $returnUrl : self::FALLBACK;
    }
}
