<?php

namespace ControleOnline\Service;

/**
 * Public base of the webhook URLs the API hands to providers and to api-whisper
 * (api-platform-integration#648). WEBHOOK_BASE_URL wins; without it production
 * (api.controleonline.com) uses https://webhook.controleonline.com and every other
 * environment keeps the host that is serving it, so dev/staging never deliver to production.
 */
final class WebhookBaseUrl
{
    private const PRODUCTION_API_HOST = 'api.controleonline.com';
    private const PRODUCTION_WEBHOOK_BASE = 'https://webhook.controleonline.com';

    public static function resolve(string $fallbackBase): string
    {
        $configured = trim((string) ($_ENV['WEBHOOK_BASE_URL'] ?? $_SERVER['WEBHOOK_BASE_URL'] ?? ''));
        if (preg_match('#^https?://[^/@?\#\s]+(/[^?\#\s]*)?$#i', $configured) === 1) {
            return rtrim($configured, '/');
        }

        return strtolower((string) parse_url($fallbackBase, PHP_URL_HOST)) === self::PRODUCTION_API_HOST
            ? self::PRODUCTION_WEBHOOK_BASE
            : rtrim($fallbackBase, '/');
    }

    /**
     * True when a URL registered at a provider still points to the production API host and the same
     * path now belongs to the production webhook host. Never true from dev/staging or a custom base.
     */
    public static function isLegacyUrl(string $registered, string $target): bool
    {
        return str_starts_with($target, self::PRODUCTION_WEBHOOK_BASE . '/')
            && strtolower((string) parse_url($registered, PHP_URL_HOST)) === self::PRODUCTION_API_HOST
            && parse_url($registered, PHP_URL_PATH) === parse_url($target, PHP_URL_PATH);
    }
}
