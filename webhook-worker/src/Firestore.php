<?php

declare(strict_types=1);

namespace WebhookWorker;

/**
 * webhooks/{provider}/events/{id} in Firestore, written by webhook-receiver/: read, delete and mark a
 * failed attempt. Plain REST. Token: metadata server of the Google runtime (no key file) or, on another
 * host, a service account JSON. Needs datastore.entities get, list, update and delete (webhookQueueWorker).
 */
final class Firestore
{
    private const BASE = 'https://firestore.googleapis.com/v1/';
    private const METADATA = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';

    private ?string $token = null;
    private int $tokenExpires = 0;

    /** @param \Closure(string): string $env FIRESTORE_PROJECT and FIRESTORE_CREDENTIALS of this queue (Queues) */
    public function __construct(private readonly \Closure $env, private readonly \Closure $http)
    {
    }

    public function project(): string
    {
        return ($this->env)('FIRESTORE_PROJECT');
    }

    /** One collection-group query reads every provider at once (an empty queue costs 1 read). */
    public function pending(int $limit): array
    {
        [$status, $body] = $this->request('POST', 'documents:runQuery', ['structuredQuery' => [
            'from' => [['collectionId' => 'events', 'allDescendants' => true]],
            'limit' => max(1, min($limit, 500)),
        ]]);
        if ($status !== 200) {
            throw new \RuntimeException('Firestore query failed: HTTP ' . $status);
        }
        $events = [];
        foreach ((array) json_decode($body, true) as $row) {
            $event = self::event((array) ($row['document'] ?? []));
            if ($event !== null) {
                $events[] = $event;
            }
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) ($a['receivedAt'] ?? ''), (string) ($b['receivedAt'] ?? '')));

        return $events;
    }

    /** null = already processed and removed. */
    public function get(string $provider, string $id): ?array
    {
        [$status, $body] = $this->request('GET', self::path($provider, $id));
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new \RuntimeException('Firestore read failed: HTTP ' . $status);
        }

        return self::event((array) json_decode($body, true));
    }

    /** Idempotent: a missing event is not an error. */
    public function delete(string $provider, string $id): void
    {
        [$status] = $this->request('DELETE', self::path($provider, $id));
        if ($status !== 200 && $status !== 404) {
            throw new \RuntimeException(sprintf('Firestore delete failed for %s/%s: HTTP %d', $provider, $id, $status));
        }
    }

    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void
    {
        $fields = [
            'attempts' => ['integerValue' => (string) $attempts],
            'lastStatus' => ['integerValue' => (string) $status],
            'lastError' => ['stringValue' => mb_substr($error, 0, 500)],
            'lastAttemptAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
        ];
        $mask = implode('&', array_map(static fn (string $f): string => 'updateMask.fieldPaths=' . $f, array_keys($fields)));
        [$code] = $this->request('PATCH', self::path($provider, $id) . '?' . $mask . '&currentDocument.exists=true', ['fields' => $fields]);
        if ($code !== 200 && $code !== 404) {
            throw new \RuntimeException(sprintf('Firestore update failed for %s/%s: HTTP %d', $provider, $id, $code));
        }
    }

    private static function path(string $provider, string $id): string
    {
        return 'documents/webhooks/' . rawurlencode($provider) . '/events/' . rawurlencode($id);
    }

    /** Typed document -> event with 'provider' and 'id'; null when it is not a webhook event. */
    private static function event(array $document): ?array
    {
        if (preg_match('#/documents/webhooks/([^/]+)/events/([^/]+)$#', (string) ($document['name'] ?? ''), $m) !== 1) {
            return null;
        }

        return ['provider' => $m[1], 'id' => $m[2]] + array_map(self::value(...), (array) ($document['fields'] ?? []));
    }

    private static function value(array $value): mixed
    {
        return match (true) {
            isset($value['integerValue']) => (int) $value['integerValue'],
            isset($value['booleanValue']) => (bool) $value['booleanValue'],
            isset($value['mapValue']) => array_map(self::value(...), (array) ($value['mapValue']['fields'] ?? [])),
            default => (string) ($value['stringValue'] ?? $value['timestampValue'] ?? ''),
        };
    }

    /** @return array{0: int, 1: string} */
    private function request(string $method, string $path, ?array $json = null): array
    {
        $project = ($this->env)('FIRESTORE_PROJECT');
        if ($project === '') {
            throw new \RuntimeException('FIRESTORE_PROJECT is not set');
        }
        $url = self::BASE . 'projects/' . rawurlencode($project) . '/databases/' . rawurlencode(($this->env)('FIRESTORE_DATABASE') ?: '(default)') . '/' . $path;
        $headers = ['Authorization: Bearer ' . $this->token(), 'Content-Type: application/json'];

        return ($this->http)($method, $url, $json === null ? '' : (string) json_encode($json), $headers, 20);
    }

    private function token(): string
    {
        if ($this->token !== null && $this->tokenExpires > time() + 300) {
            return $this->token;
        }
        $source = ($this->env)('FIRESTORE_CREDENTIALS');
        if ($source === '') {
            [$status, $body] = ($this->http)('GET', self::METADATA, '', ['Metadata-Flavor: Google'], 5);
        } else {
            if (!str_starts_with($source, '{')) {
                $source = is_file($source) ? (string) file_get_contents($source) : '';
            }
            [$status, $body] = $this->serviceAccount((array) json_decode($source, true));
        }
        $decoded = json_decode($body, true);
        if ($status !== 200 || empty($decoded['access_token'])) {
            throw new \RuntimeException('Could not get a Firestore access token: HTTP ' . $status);
        }
        $this->tokenExpires = time() + (int) ($decoded['expires_in'] ?? 3600);

        return $this->token = (string) $decoded['access_token'];
    }

    /** @return array{0: int, 1: string} */
    private function serviceAccount(array $credentials): array
    {
        if (empty($credentials['client_email']) || empty($credentials['private_key'])) {
            throw new \RuntimeException('FIRESTORE_CREDENTIALS is not a service account');
        }
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $now = time();
        $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64((string) json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/datastore',
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the service account JWT');
        }

        return ($this->http)('POST', $tokenUri, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . $b64($signature),
        ]), ['Content-Type: application/x-www-form-urlencoded'], 10);
    }
}
