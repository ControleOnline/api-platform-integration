<?php

namespace ControleOnline\Service;

/**
 * Last-receipt registry for marketplace webhooks (api-platform-integration#390).
 *
 * The C3PO monitor needs to know when each webhook (iFood, 99Food) last delivered
 * an authenticated event/healthcheck, so absence can alert instead of only being
 * noticed when the marketplace complains by e-mail. The registry is a small JSON
 * file per integration on the host that receives the webhook: no database write
 * on the hot path (the iFood KEEPALIVE must answer fast), throttled to at most
 * one write per THROTTLE_SECONDS, atomic via tmp file + rename.
 *
 * Directory: WEBHOOK_RECEIPT_DIR env, or sys temp dir. On shared hosting each
 * environment (dev/staging/production) is a different host/account, so each one
 * keeps its own registry and the monitor checks the production health endpoint.
 */
final class WebhookReceipt
{
    public const THROTTLE_SECONDS = 30;

    /** Integrations with a health endpoint, and their default absence threshold. */
    public const DEFAULT_MAX_AGE_SECONDS = [
        'ifood' => 900,
        '99food' => 86400,
    ];

    public static function record(string $integration, string $eventType): void
    {
        $integration = self::normalize($integration);
        if (null === $integration) {
            return;
        }

        try {
            $file = self::file($integration);
            $now = time();
            if (is_file($file) && $now - (int) filemtime($file) < self::THROTTLE_SECONDS) {
                return;
            }

            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return;
            }

            $payload = json_encode([
                'integration' => $integration,
                'event_type' => $eventType,
                'last_received_at' => $now,
            ], JSON_UNESCAPED_SLASHES);
            if (false === $payload) {
                return;
            }

            $tmp = $file . '.' . getmypid() . '.tmp';
            if (false !== @file_put_contents($tmp, $payload, LOCK_EX)) {
                @rename($tmp, $file);
            }
        } catch (\Throwable) {
            // Receipt tracking must never break webhook delivery.
        }
    }

    /** @return array{integration: string, event_type: ?string, last_received_at: int, age_seconds: int}|null */
    public static function last(string $integration): ?array
    {
        $integration = self::normalize($integration);
        if (null === $integration) {
            return null;
        }

        $file = self::file($integration);
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);
        $at = is_array($data) ? (int) ($data['last_received_at'] ?? 0) : 0;
        if ($at <= 0) {
            $at = (int) filemtime($file);
        }
        if ($at <= 0) {
            return null;
        }

        return [
            'integration' => $integration,
            'event_type' => is_array($data) && is_string($data['event_type'] ?? null) ? $data['event_type'] : null,
            'last_received_at' => $at,
            'age_seconds' => max(0, time() - $at),
        ];
    }

    public static function maxAgeSeconds(string $integration): int
    {
        $integration = self::normalize($integration) ?? 'ifood';
        $envKey = 'WEBHOOK_' . strtoupper($integration) . '_MAX_AGE_SECONDS';
        $value = $_ENV[$envKey] ?? $_SERVER[$envKey] ?? getenv($envKey);

        return is_numeric($value) && (int) $value > 0
            ? (int) $value
            : self::DEFAULT_MAX_AGE_SECONDS[$integration];
    }

    public static function normalize(string $integration): ?string
    {
        $integration = strtolower(trim($integration));
        $integration = match ($integration) {
            'ifood' => 'ifood',
            '99food', 'food99', '99' => '99food',
            default => null,
        };

        return $integration;
    }

    private static function file(string $integration): string
    {
        $dir = $_ENV['WEBHOOK_RECEIPT_DIR'] ?? $_SERVER['WEBHOOK_RECEIPT_DIR'] ?? getenv('WEBHOOK_RECEIPT_DIR');
        if (!is_string($dir) || '' === trim($dir)) {
            $dir = sys_get_temp_dir() . '/controleonline-webhook-receipts';
        }

        return rtrim($dir, '/') . '/' . $integration . '.json';
    }
}
