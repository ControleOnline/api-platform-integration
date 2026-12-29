<?php

namespace ControleOnline\Service\RealtimeFirebase;

use Google\Auth\Credentials\ServiceAccountCredentials;

/**
 * Service account and database URL of the Realtime Database, read from the environment:
 * FIREBASE_MESSAGING_SERVICE_ACCOUNT (JSON or base64 of it) and FIREBASE_MESSAGING_DATABASE_URL.
 * Missing or invalid values only mean "not configured"; nothing here logs or exposes the key.
 */
class FirebaseMessagingAccount
{
    public const ACCOUNT_ENV = 'FIREBASE_MESSAGING_SERVICE_ACCOUNT';
    public const DATABASE_URL_ENV = 'FIREBASE_MESSAGING_DATABASE_URL';
    private const SCOPES = [
        'https://www.googleapis.com/auth/firebase.database',
        'https://www.googleapis.com/auth/userinfo.email',
    ];
    private const CUSTOM_TOKEN_AUDIENCE = 'https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit';
    public const CUSTOM_TOKEN_TTL = 3600;

    private ?string $accessToken = null;
    private int $accessTokenExpiresAt = 0;

    /** @param array<string, string>|null $environment only for tests */
    public function __construct(private ?array $environment = null) {}

    public function isConfigured(): bool
    {
        return $this->serviceAccount() !== null && $this->databaseUrl() !== '';
    }

    public function databaseUrl(): string
    {
        $url = rtrim($this->env(self::DATABASE_URL_ENV), '/');

        return str_starts_with($url, 'https://') ? $url : '';
    }

    public function accessToken(): string
    {
        if ($this->accessToken !== null && $this->accessTokenExpiresAt > time()) {
            return $this->accessToken;
        }

        $token = (new ServiceAccountCredentials(self::SCOPES, $this->requireServiceAccount()))
            ->fetchAuthToken(\Google\Auth\HttpHandler\HttpHandlerFactory::build(
                new \GuzzleHttp\Client(['timeout' => 3, 'connect_timeout' => 2])
            ));
        if (empty($token['access_token'])) {
            throw new \RuntimeException('Unable to get a Firebase database access token.');
        }
        $this->accessToken = (string) $token['access_token'];
        $this->accessTokenExpiresAt = time() + max(60, (int) ($token['expires_in'] ?? 3600)) - 60;

        return $this->accessToken;
    }

    /** Firebase Auth custom token (RS256 JWT) for signInWithCustomToken. */
    public function customToken(string $uid, array $claims): string
    {
        $account = $this->requireServiceAccount();
        $now = time();
        $unsigned = $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.'
            . $this->base64Url((string) json_encode([
                'iss' => $account['client_email'],
                'sub' => $account['client_email'],
                'aud' => self::CUSTOM_TOKEN_AUDIENCE,
                'iat' => $now,
                'exp' => $now + self::CUSTOM_TOKEN_TTL,
                'uid' => $uid,
                'claims' => $claims,
            ], JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Unable to sign the Firebase custom token.');
        }

        return $unsigned . '.' . $this->base64Url($signature);
    }

    private function serviceAccount(): ?array
    {
        $source = $this->env(self::ACCOUNT_ENV);
        if ($source === '') {
            return null;
        }
        if ($source[0] !== '{') {
            $source = (string) base64_decode($source, true);
        }
        $account = json_decode($source, true);

        return is_array($account) && !empty($account['client_email']) && !empty($account['private_key']) ? $account : null;
    }

    private function requireServiceAccount(): array
    {
        return $this->serviceAccount()
            ?? throw new \RuntimeException(self::ACCOUNT_ENV . ' is missing or invalid.');
    }

    private function env(string $name): string
    {
        if ($this->environment !== null) {
            return trim((string) ($this->environment[$name] ?? ''));
        }

        return trim((string) ($_ENV[$name] ?? $_SERVER[$name] ?? getenv($name) ?: ''));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
