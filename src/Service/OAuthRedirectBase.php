<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Base URL that OAuth providers (Mercado Livre, Shopee, Amazon, LinkedIn, Google, Uber)
 * redirect back to. Set OAUTH_REDIRECT_BASE=https://auth.controleonline.com to move every
 * return to the auth host; unset (or invalid) keeps the host that built the authorization link.
 * The value is baked into the signed state (redirect_uri), so in-flight authorizations still
 * exchange their code against the redirect_uri they started with.
 *
 * A provider can override it with its own variable (e.g. OAUTH_SHOPEE_REDIRECT_BASE), so one
 * app whose console only accepts the auth host can move without moving every other provider.
 */
final class OAuthRedirectBase
{
    public static function resolve(string $fallbackBase, ?string $providerVariable = null): string
    {
        if ($providerVariable !== null && self::isValidBase(self::env($providerVariable))) {
            return rtrim(self::env($providerVariable), '/');
        }

        $configured = self::env('OAUTH_REDIRECT_BASE');
        $parts = $configured === '' ? false : parse_url($configured);
        if (
            !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass'])
        ) {
            return rtrim($fallbackBase, '/');
        }

        return rtrim($configured, '/');
    }

    private static function isValidBase(string $value): bool
    {
        $parts = $value === '' ? false : parse_url($value);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    public static function env(string $name): string
    {
        return trim((string) ($_ENV[$name] ?? $_SERVER[$name] ?? ''));
    }
}
