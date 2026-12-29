<?php

namespace ControleOnline\Service\RealtimeFirebase;

/** Path and key rules of the Realtime Database inbox (api-community#1023). */
final class RealtimeFirebaseKeys
{
    /** Ordered as ASCII, so push ids sort by creation time. */
    private const PUSH_ALPHABET = '-0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';
    private const MAX_KEY_BYTES = 768;

    /** Keys cannot hold . # $ [ ] / or control characters: each becomes ~XX ("~" too, so it is reversible). */
    public static function encode(string $value): string
    {
        $encoded = preg_replace_callback(
            '/[.#$\[\]\/~\x00-\x1F\x7F]/',
            static fn (array $match): string => sprintf('~%02X', ord($match[0])),
            $value,
        );

        return strlen($encoded) > self::MAX_KEY_BYTES ? 'sha256-' . hash('sha256', $value) : $encoded;
    }

    public static function inboxPath(string $tenantKey, string $deviceKey): string
    {
        return 'tenants/' . $tenantKey . '/devices/' . $deviceKey . '/inbox';
    }

    /** First 8 characters of every push id created at this millisecond. */
    public static function pushIdPrefix(int $milliseconds): string
    {
        $prefix = '';
        for ($i = 0; $i < 8; $i++) {
            $prefix = self::PUSH_ALPHABET[$milliseconds % 64] . $prefix;
            $milliseconds = intdiv($milliseconds, 64);
        }

        return $prefix;
    }

    public static function pushId(?int $milliseconds = null): string
    {
        $id = self::pushIdPrefix($milliseconds ?? (int) floor(microtime(true) * 1000));
        for ($i = 0; $i < 12; $i++) {
            $id .= self::PUSH_ALPHABET[random_int(0, 63)];
        }

        return $id;
    }
}
