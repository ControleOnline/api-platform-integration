<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * HMAC between the separate webhook worker and the API (api-community#1086), and between the
 * Firebase trigger and the worker. One scheme on both sides:
 *
 *   X-Worker-Timestamp: <unix seconds>
 *   X-Worker-Signature: sha256=<hex hmac_sha256(secret, "<timestamp>.<raw body>")>
 *
 * The timestamp is signed and must be within WINDOW seconds, so a captured request cannot be replayed
 * later. The secret lives only in the environment of each host (TeamPass), never in the repository.
 */
final class WorkerSignature
{
    public const TIMESTAMP_HEADER = 'X-Worker-Timestamp';
    public const SIGNATURE_HEADER = 'X-Worker-Signature';
    public const WINDOW = 300;
    public const MIN_SECRET_LENGTH = 32;

    /** @return array<string, string> headers to send with $body */
    public static function headers(string $secret, string $body, ?int $now = null): array
    {
        $timestamp = (string) ($now ?? time());

        return [
            self::TIMESTAMP_HEADER => $timestamp,
            self::SIGNATURE_HEADER => 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret),
        ];
    }

    public static function verify(string $secret, string $timestamp, string $signature, string $body, ?int $now = null): bool
    {
        if (!self::usableSecret($secret) || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::WINDOW) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature);
    }

    /** A short or empty secret disables the endpoint instead of accepting weak signatures. */
    public static function usableSecret(string $secret): bool
    {
        return strlen($secret) >= self::MIN_SECRET_LENGTH;
    }
}
