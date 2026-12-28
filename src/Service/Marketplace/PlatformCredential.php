<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

/**
 * Developer credentials of a marketplace app (Shopee partner, Amazon LWA) belong to the Controle Online platform and
 * serve every company: the platform environment (OAUTH_SHOPEE_*, OAUTH_AMAZON_*) wins, and a per-company config is only
 * a fallback for installs that have no environment value.
 */
final class PlatformCredential
{
    public static function fromEnvironment(string $key): string
    {
        return trim((string) ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: ''));
    }

    /** @param callable(): string $companyValue lazy reader of the per-company fallback */
    public static function resolve(string $key, callable $companyValue): string
    {
        $fromEnvironment = self::fromEnvironment($key);

        return $fromEnvironment !== '' ? $fromEnvironment : trim((string) $companyValue());
    }
}
