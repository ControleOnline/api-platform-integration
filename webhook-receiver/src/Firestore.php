<?php

declare(strict_types=1);

namespace WebhookReceiver;

/**
 * Firestore REST writer with a service account (JWT bearer grant signed with openssl, no libraries).
 * Writes webhooks/{provider}/events/{id}. 409 (document already exists) = identical redelivery = success.
 * The service account only needs datastore.entities.create (custom role webhookQueueWriter in controle-online).
 */
final class Firestore
{
    /** @param array{project_id?: string, client_email: string, private_key: string, token_uri?: string} $credentials */
    public function __construct(
        private readonly array $credentials,
        private readonly string $project,
        private readonly string $database = '(default)',
        private readonly string $cacheDir = '',
    ) {
    }

    /** @param array<string, mixed> $document */
    public function write(string $provider, string $id, array $document): void
    {
        $url = sprintf(
            'https://firestore.googleapis.com/v1/projects/%s/databases/%s/documents/webhooks/%s/events?documentId=%s',
            rawurlencode($this->project),
            rawurlencode($this->database),
            rawurlencode($provider),
            rawurlencode($id),
        );
        [$status] = $this->http('POST', $url, json_encode(['fields' => self::fields($document)], JSON_UNESCAPED_SLASHES), [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
        ], 6);
        if ($status !== 200 && $status !== 409) {
            throw new \RuntimeException('Firestore write failed: HTTP ' . $status);
        }
    }

    /** @param array<string, mixed> $values */
    public static function fields(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[(string) $key] = self::value($value);
        }

        return $out;
    }

    private static function value(mixed $value): array
    {
        return match (true) {
            is_int($value) => ['integerValue' => (string) $value],
            is_bool($value) => ['booleanValue' => $value],
            is_array($value) => ['mapValue' => ['fields' => (object) self::fields($value)]],
            is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) === 1 => ['timestampValue' => $value],
            default => ['stringValue' => (string) $value],
        };
    }

    private function token(): string
    {
        $file = $this->cacheDir !== '' ? $this->cacheDir . '/token-' . sha1($this->credentials['client_email']) . '.json' : '';
        if ($file !== '' && is_file($file)) {
            $cached = json_decode((string) @file_get_contents($file), true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 300) {
                return (string) $cached['access_token'];
            }
        }
        $now = time();
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $tokenUri = $this->credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
            'iss' => $this->credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/datastore',
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $signature, $this->credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the service account JWT');
        }
        [$status, $body] = $this->http('POST', $tokenUri, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . $b64($signature),
        ]), ['Content-Type: application/x-www-form-urlencoded'], 6);
        $decoded = json_decode($body, true);
        if ($status !== 200 || !is_array($decoded) || empty($decoded['access_token'])) {
            throw new \RuntimeException('Service account token exchange failed: HTTP ' . $status);
        }
        if ($file !== '' && (is_dir($this->cacheDir) || @mkdir($this->cacheDir, 0700, true))) {
            $tmp = $file . '.' . getmypid() . '.tmp';
            if (false !== @file_put_contents($tmp, json_encode(['access_token' => $decoded['access_token'], 'expires_at' => $now + (int) ($decoded['expires_in'] ?? 3600)]), LOCK_EX)) {
                @chmod($tmp, 0600);
                @rename($tmp, $file);
            }
        }

        return (string) $decoded['access_token'];
    }

    /** @return array{0: int, 1: string} */
    private function http(string $method, string $url, string $body, array $headers, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 3,
            // Skips the IPv6 attempt, which can delay each event on a shared host.
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new \RuntimeException('Firestore unreachable');
        }

        return [$status, (string) $response];
    }
}
