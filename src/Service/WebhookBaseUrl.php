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
     * Full webhook URL for a short path ("/transcription", "/asaas/return/7", "/mercadolivre"). The production
     * webhook host takes it as is (https://webhook.controleonline.com/{provider}); any other base is an API
     * host, which only has the long routes.
     */
    public static function url(string $fallbackBase, string $path): string
    {
        $base = self::resolve($fallbackBase);
        if ($base === self::PRODUCTION_WEBHOOK_BASE) {
            return $base . $path;
        }

        return $base . ($path === '/mercadolivre' ? '/oauth/mercadolivre/notifications' : '/webhook' . $path);
    }

    /**
     * True when a URL registered at a provider is an older address (production API host, or the "/webhook/..."
     * path on the webhook host) of the target on the production webhook host. Never true from dev/staging or a
     * custom base.
     */
    public static function isLegacyUrl(string $registered, string $target): bool
    {
        $hosts = [self::PRODUCTION_API_HOST, (string) parse_url(self::PRODUCTION_WEBHOOK_BASE, PHP_URL_HOST)];
        $path = preg_replace('#^/webhook(?=/)#', '', (string) parse_url($registered, PHP_URL_PATH));

        return $registered !== $target
            && str_starts_with($target, self::PRODUCTION_WEBHOOK_BASE . '/')
            && in_array(strtolower((string) parse_url($registered, PHP_URL_HOST)), $hosts, true)
            && $path === parse_url($target, PHP_URL_PATH);
    }
}
