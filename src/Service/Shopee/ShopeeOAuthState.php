<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

/**
 * HMAC-signed, short-lived OAuth state. Shopee only echoes back the redirect URL,
 * so this state (carrying the company id) is embedded in it; the signature
 * prevents a forged callback from binding someone else's shop to a company.
 */
class ShopeeOAuthState
{
    public const TTL_SECONDS = 900;

    public function encode(array $payload): string
    {
        $payload['issued_at'] = $payload['issued_at'] ?? time();
        $body = $this->base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        return $body . '.' . hash_hmac('sha256', $body, $this->secret());
    }

    public function decode(string $state): ?array
    {
        [$body, $signature] = array_pad(explode('.', trim($state), 2), 2, '');
        if ($body === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $body, $this->secret()), $signature)) {
            return null;
        }
        $payload = json_decode($this->base64UrlDecode($body), true);
        if (!is_array($payload)) {
            return null;
        }
        $issuedAt = (int) ($payload['issued_at'] ?? 0);
        if ($issuedAt <= 0 || $issuedAt < time() - self::TTL_SECONDS) {
            return null;
        }

        return $payload;
    }

    private function secret(): string
    {
        $secret = trim((string) ($_ENV['OAUTH_SHOPEE_STATE_SECRET'] ?? $_SERVER['OAUTH_SHOPEE_STATE_SECRET']
            ?? $_ENV['APP_SECRET'] ?? $_SERVER['APP_SECRET'] ?? ''));
        if ($secret === '') {
            throw new \RuntimeException('OAUTH_SHOPEE_STATE_SECRET or APP_SECRET must be configured');
        }

        return $secret;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }
}
