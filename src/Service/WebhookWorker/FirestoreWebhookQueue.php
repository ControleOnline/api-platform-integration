<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\WebhookInbox\FirestoreWebhookInbox;
use ControleOnline\Service\WebhookInbox\WebhookInboxConfig;
use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Worker side of webhooks/{provider}/events/{id} in Firestore (project controleonline-integrations),
 * written by webhook-receiver/. One collection-group query reads every provider at once (1 read per
 * event; an empty poll costs 1 read), so polling each minute stays far below the free quota.
 *
 * Env: WEBHOOK_FIRESTORE_PROJECT, WEBHOOK_FIRESTORE_CREDENTIALS (service account JSON text or path),
 * WEBHOOK_FIRESTORE_DATABASE (optional). The service account needs "Cloud Datastore User".
 */
final class FirestoreWebhookQueue implements WebhookQueue
{
    private const BASE = 'https://firestore.googleapis.com/v1/';

    private ClientInterface $http;
    private ?string $token = null;
    private int $tokenExpires = 0;

    public function __construct(?ClientInterface $http = null, private readonly ?\Closure $tokenProvider = null)
    {
        $this->http = $http ?? new Client(['timeout' => 20, 'connect_timeout' => 5, 'http_errors' => false]);
    }

    public function pending(int $limit): array
    {
        $response = $this->request('POST', 'documents:runQuery', ['structuredQuery' => [
            'from' => [['collectionId' => 'events', 'allDescendants' => true]],
            'limit' => max(1, min($limit, 500)),
        ]]);
        if ($response['status'] !== 200) {
            throw new \RuntimeException('Firestore query failed: HTTP ' . $response['status']);
        }
        $documents = [];
        foreach ((array) json_decode($response['body'], true) as $row) {
            if (!isset($row['document']['name'])) {
                continue;
            }
            // .../documents/webhooks/{provider}/events/{id}
            if (preg_match('#/documents/webhooks/([^/]+)/events/([^/]+)$#', (string) $row['document']['name'], $m) !== 1) {
                continue;
            }
            $documents[] = ['provider' => $m[1], 'id' => $m[2]] + FirestoreWebhookInbox::decodeFields($row['document']['fields'] ?? []);
        }
        usort($documents, static fn (array $a, array $b): int => strcmp((string) ($a['receivedAt'] ?? ''), (string) ($b['receivedAt'] ?? '')));

        return $documents;
    }

    public function delete(string $provider, string $id): void
    {
        $response = $this->request('DELETE', self::path($provider, $id));
        if (!in_array($response['status'], [200, 404], true)) {
            throw new \RuntimeException(sprintf('Firestore delete failed for %s/%s: HTTP %d', $provider, $id, $response['status']));
        }
    }

    public function markFailed(string $provider, string $id, int $attempts, int $status, string $error): void
    {
        $values = ['attempts' => $attempts, 'lastStatus' => $status, 'lastError' => mb_substr($error, 0, 500), 'lastAttemptAt' => new \DateTimeImmutable()];
        $mask = implode('&', array_map(static fn (string $f): string => 'updateMask.fieldPaths=' . rawurlencode($f), array_keys($values)));
        $response = $this->request('PATCH', self::path($provider, $id) . '?' . $mask . '&currentDocument.exists=true', ['fields' => FirestoreWebhookInbox::encodeFields($values)]);
        if (!in_array($response['status'], [200, 404], true)) {
            throw new \RuntimeException(sprintf('Firestore update failed for %s/%s: HTTP %d', $provider, $id, $response['status']));
        }
    }

    private static function path(string $provider, string $id): string
    {
        return 'documents/webhooks/' . rawurlencode($provider) . '/events/' . rawurlencode($id);
    }

    /** @return array{status: int, body: string} */
    private function request(string $method, string $path, ?array $json = null): array
    {
        $project = WebhookInboxConfig::env('WEBHOOK_FIRESTORE_PROJECT');
        $database = WebhookInboxConfig::env('WEBHOOK_FIRESTORE_DATABASE') ?: '(default)';
        if ($project === '') {
            throw new \RuntimeException('WEBHOOK_FIRESTORE_PROJECT is not set');
        }
        $options = ['headers' => ['Authorization' => 'Bearer ' . $this->accessToken()]];
        if ($json !== null) {
            $options['json'] = $json;
        }
        $response = $this->http->request($method, self::BASE . 'projects/' . rawurlencode($project) . '/databases/' . rawurlencode($database) . '/' . $path, $options);

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }

    private function accessToken(): string
    {
        if ($this->token !== null && $this->tokenExpires > time() + 300) {
            return $this->token;
        }
        if ($this->tokenProvider !== null) {
            return $this->token = ($this->tokenProvider)();
        }
        $source = WebhookInboxConfig::env('WEBHOOK_FIRESTORE_CREDENTIALS');
        if ($source !== '' && !str_starts_with($source, '{')) {
            $source = is_file($source) && is_readable($source) ? (string) file_get_contents($source) : '';
        }
        $credentials = json_decode($source, true);
        if (!is_array($credentials) || !isset($credentials['client_email'], $credentials['private_key'])) {
            throw new \RuntimeException('WEBHOOK_FIRESTORE_CREDENTIALS is missing or not a service account');
        }
        $token = (new ServiceAccountCredentials('https://www.googleapis.com/auth/datastore', $credentials))->fetchAuthToken();
        if (empty($token['access_token'])) {
            throw new \RuntimeException('Firestore service account did not return an access token');
        }
        $this->tokenExpires = time() + (int) ($token['expires_in'] ?? 3600);

        return $this->token = (string) $token['access_token'];
    }
}
