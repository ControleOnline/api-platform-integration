<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

/**
 * Environment of the webhook receiver (api-platform-integration#486). Values live in the host env
 * (credentials in TeamPass), never in the repository.
 *
 * Receiver host (webhook.controleonline.com):
 *   WEBHOOK_RECEIVER_MODE=1                          intercept the provider paths and store
 *   WEBHOOK_FIRESTORE_<SLUG>_PROJECT                 Firebase project of that integration
 *   WEBHOOK_FIRESTORE_<SLUG>_CREDENTIALS             service account: JSON text or file path
 *   WEBHOOK_FIRESTORE_<SLUG>_DATABASE                optional, default "(default)"
 *   WEBHOOK_INBOX_TOKEN                              bearer token of the read API
 *   WEBHOOK_INBOX_RETENTION_DAYS                     optional, default 7
 * <SLUG> is the integration in upper case with non-alphanumerics removed: IFOOD, 99FOOD, UBER,
 * WHATSAPP, GITHUB, ASAAS, CLICKSIGN, MERCADOLIVRE.
 *
 * API / worker (replay):
 *   WEBHOOK_INBOX_BASE_URL   e.g. https://webhook.controleonline.com
 *   WEBHOOK_INBOX_TOKEN      same token
 *   WEBHOOK_REPLAY_TARGET    e.g. https://api.controleonline.com (handlers that process the event)
 */
final class WebhookInboxConfig
{
    public const COLLECTION = 'integration';

    public static function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    public static function receiverEnabled(): bool
    {
        return in_array(strtolower(self::env('WEBHOOK_RECEIVER_MODE')), ['1', 'true', 'yes', 'on'], true);
    }

    public static function slug(string $integration): string
    {
        return strtoupper((string) preg_replace('/[^a-z0-9]/i', '', $integration));
    }

    public static function project(string $integration): string
    {
        return self::env('WEBHOOK_FIRESTORE_' . self::slug($integration) . '_PROJECT');
    }

    public static function database(string $integration): string
    {
        $database = self::env('WEBHOOK_FIRESTORE_' . self::slug($integration) . '_DATABASE');

        return $database !== '' ? $database : '(default)';
    }

    /** @return array<string, mixed>|null decoded service account of the integration */
    public static function credentials(string $integration): ?array
    {
        $source = self::env('WEBHOOK_FIRESTORE_' . self::slug($integration) . '_CREDENTIALS');
        if ($source === '') {
            return null;
        }
        if (!str_starts_with($source, '{')) {
            $source = is_file($source) && is_readable($source) ? (string) file_get_contents($source) : '';
        }
        $decoded = json_decode($source, true);

        return is_array($decoded) && isset($decoded['client_email'], $decoded['private_key']) ? $decoded : null;
    }

    public static function token(): string
    {
        return self::env('WEBHOOK_INBOX_TOKEN');
    }

    public static function retentionDays(): int
    {
        $days = self::env('WEBHOOK_INBOX_RETENTION_DAYS');

        return ctype_digit($days) && (int) $days > 0 ? (int) $days : 7;
    }
}
