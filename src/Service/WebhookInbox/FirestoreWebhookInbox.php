<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Webhook inbox on Firestore, one Firebase project/database per integration (Kim, 23/12), through
 * the Firestore REST API so the receiver needs no gRPC extension on shared hosting.
 *
 * Collection: "integration" (the transient entry queue). Document id: WebhookEvent::key().
 * Quota of the free plan (Spark) per project/day: 20k writes, 50k reads, 20k deletes, 1 GiB.
 * Each event costs 1 write on receipt, 1 read on replay and 1 write on consolidation (+1 delete
 * on purge): iFood (~4k/day, the largest) stays at ~8k writes/day.
 *
 * Ordering of the pending query needs the composite index (status ASC, receivedAt ASC) of the
 * collection; without it the query falls back to the automatic single-field index and the result
 * is sorted here (see docs/technical/webhook-receiver.md).
 */
final class FirestoreWebhookInbox implements WebhookInboxStore
{
    private const BASE = 'https://firestore.googleapis.com/v1/';
    private const SCOPE = 'https://www.googleapis.com/auth/datastore';

    private ClientInterface $http;
    /** @var \Closure(string): array{project: string, database: string, credentials: ?array} */
    private \Closure $configProvider;
    /** @var \Closure(array): string */
    private \Closure $tokenProvider;

    public function __construct(?ClientInterface $http = null, ?\Closure $configProvider = null, ?\Closure $tokenProvider = null)
    {
        // Short timeouts: the receiver must answer the provider fast; a slow Firestore becomes a 503
        // and the provider redelivers.
        $this->http = $http ?? new Client(['timeout' => 6, 'connect_timeout' => 3, 'http_errors' => false]);
        $this->configProvider = $configProvider ?? static fn (string $integration): array => [
            'project' => WebhookInboxConfig::project($integration),
            'database' => WebhookInboxConfig::database($integration),
            'credentials' => WebhookInboxConfig::credentials($integration),
        ];
        $this->tokenProvider = $tokenProvider ?? self::serviceAccountToken(...);
    }

    public function store(WebhookEvent $event): string
    {
        $id = $event->key();
        $response = $this->request($event->integration, 'POST', 'documents/' . WebhookInboxConfig::COLLECTION . '?documentId=' . $id, [
            'fields' => self::encodeFields($event->toDocument()),
        ]);
        $status = $response->getStatusCode();
        // 409 ALREADY_EXISTS: identical redelivery, already stored.
        if ($status === 200 || $status === 409) {
            return $id;
        }

        throw new WebhookInboxException(sprintf('Firestore store failed for %s: HTTP %d', $event->integration, $status));
    }

    public function pending(string $integration, int $limit): array
    {
        $limit = max(1, min($limit, 500));
        $query = [
            'from' => [['collectionId' => WebhookInboxConfig::COLLECTION]],
            'where' => ['fieldFilter' => [
                'field' => ['fieldPath' => 'status'],
                'op' => 'EQUAL',
                'value' => ['stringValue' => WebhookEvent::STATUS_PENDING],
            ]],
            'orderBy' => [['field' => ['fieldPath' => 'receivedAt'], 'direction' => 'ASCENDING']],
            'limit' => $limit,
        ];
        $response = $this->request($integration, 'POST', 'documents:runQuery', ['structuredQuery' => $query]);
        if ($response->getStatusCode() === 400 || $response->getStatusCode() === 412) {
            // FAILED_PRECONDITION: composite index not created yet.
            unset($query['orderBy']);
            $response = $this->request($integration, 'POST', 'documents:runQuery', ['structuredQuery' => $query]);
        }
        $documents = $this->queryDocuments($integration, $response);
        usort($documents, static fn (array $a, array $b): int => self::time($a['receivedAt'] ?? null) <=> self::time($b['receivedAt'] ?? null));

        return $documents;
    }

    public function consolidate(string $integration, string $id, \DateTimeImmutable $expireAt): bool
    {
        return $this->patch($integration, $id, [
            'status' => WebhookEvent::STATUS_CONSOLIDATED,
            'consolidatedAt' => new \DateTimeImmutable(),
            'expireAt' => $expireAt,
        ]);
    }

    public function recordFailure(string $integration, string $id, int $status, string $error, int $maxAttempts): bool
    {
        $response = $this->request($integration, 'GET', 'documents/' . WebhookInboxConfig::COLLECTION . '/' . rawurlencode($id));
        if ($response->getStatusCode() !== 200) {
            return false;
        }
        $document = self::decodeFields(json_decode((string) $response->getBody(), true)['fields'] ?? []);
        // Defensive: an outage reported by any client is recorded but never consumes an attempt.
        $attempts = (int) ($document['attempts'] ?? 0) + (WebhookEvent::isTransientStatus($status) ? 0 : 1);

        return $this->patch($integration, $id, [
            'attempts' => $attempts,
            'lastStatus' => $status,
            'lastError' => mb_substr($error, 0, 500),
            'lastAttemptAt' => new \DateTimeImmutable(),
            'status' => $attempts >= $maxAttempts ? WebhookEvent::STATUS_DEAD : WebhookEvent::STATUS_PENDING,
        ]);
    }

    public function purgeExpired(string $integration, \DateTimeImmutable $now, int $limit): int
    {
        $response = $this->request($integration, 'POST', 'documents:runQuery', ['structuredQuery' => [
            'from' => [['collectionId' => WebhookInboxConfig::COLLECTION]],
            'where' => ['fieldFilter' => [
                'field' => ['fieldPath' => 'expireAt'],
                'op' => 'LESS_THAN',
                'value' => ['timestampValue' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')],
            ]],
            'limit' => max(1, min($limit, 500)),
        ]]);
        $deleted = 0;
        foreach ($this->queryDocuments($integration, $response) as $document) {
            // Only consolidated events carry expireAt; the status check is a second guard.
            if (($document['status'] ?? null) !== WebhookEvent::STATUS_CONSOLIDATED) {
                continue;
            }
            $delete = $this->request($integration, 'DELETE', 'documents/' . WebhookInboxConfig::COLLECTION . '/' . rawurlencode($document['id']));
            if ($delete->getStatusCode() === 200) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /** @param array<string, mixed> $values */
    private function patch(string $integration, string $id, array $values): bool
    {
        $mask = implode('&', array_map(static fn (string $f): string => 'updateMask.fieldPaths=' . rawurlencode($f), array_keys($values)));
        $response = $this->request(
            $integration,
            'PATCH',
            'documents/' . WebhookInboxConfig::COLLECTION . '/' . rawurlencode($id) . '?' . $mask . '&currentDocument.exists=true',
            ['fields' => self::encodeFields($values)],
        );
        if ($response->getStatusCode() === 200) {
            return true;
        }
        if ($response->getStatusCode() === 404) {
            return false;
        }

        throw new WebhookInboxException(sprintf('Firestore update failed for %s/%s: HTTP %d', $integration, $id, $response->getStatusCode()));
    }

    /** @return list<array<string, mixed>> */
    private function queryDocuments(string $integration, ResponseInterface $response): array
    {
        if ($response->getStatusCode() !== 200) {
            throw new WebhookInboxException(sprintf('Firestore query failed for %s: HTTP %d', $integration, $response->getStatusCode()));
        }
        $rows = json_decode((string) $response->getBody(), true);
        $documents = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!isset($row['document']['name'])) {
                continue;
            }
            $name = (string) $row['document']['name'];
            $documents[] = ['id' => substr($name, strrpos($name, '/') + 1)] + self::decodeFields($row['document']['fields'] ?? []);
        }

        return $documents;
    }

    private function request(string $integration, string $method, string $path, ?array $json = null): ResponseInterface
    {
        if (!WebhookRoutes::isKnown($integration)) {
            throw new WebhookInboxException('Unknown webhook integration: ' . $integration);
        }
        $config = ($this->configProvider)($integration);
        if (($config['project'] ?? '') === '' || !is_array($config['credentials'] ?? null)) {
            throw new WebhookInboxException(sprintf('Firestore of %s not configured (WEBHOOK_FIRESTORE_%s_PROJECT/_CREDENTIALS)', $integration, WebhookInboxConfig::slug($integration)));
        }
        $url = self::BASE . 'projects/' . rawurlencode($config['project']) . '/databases/' . rawurlencode($config['database'] ?: '(default)') . '/' . $path;
        $options = ['headers' => ['Authorization' => 'Bearer ' . ($this->tokenProvider)($config['credentials'])], 'http_errors' => false];
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            return $this->http->request($method, $url, $options);
        } catch (\Throwable $exception) {
            throw new WebhookInboxException(sprintf('Firestore unreachable for %s: %s', $integration, $exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Service account access token, cached in a 0600 file until 5 minutes before expiry so a webhook
     * on shared hosting does not pay one OAuth exchange per request.
     */
    private static function serviceAccountToken(array $credentials): string
    {
        $dir = sys_get_temp_dir() . '/controleonline-webhook-inbox';
        $file = $dir . '/token-' . sha1((string) $credentials['client_email']) . '.json';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 300 && is_string($cached['access_token'] ?? null)) {
            return $cached['access_token'];
        }

        $token = (new ServiceAccountCredentials(self::SCOPE, $credentials))->fetchAuthToken();
        $accessToken = (string) ($token['access_token'] ?? '');
        if ($accessToken === '') {
            throw new WebhookInboxException('Firestore service account did not return an access token');
        }
        if (is_dir($dir) || @mkdir($dir, 0700, true)) {
            $tmp = $file . '.' . getmypid() . '.tmp';
            if (false !== @file_put_contents($tmp, json_encode(['access_token' => $accessToken, 'expires_at' => time() + (int) ($token['expires_in'] ?? 3600)]), LOCK_EX)) {
                @chmod($tmp, 0600);
                @rename($tmp, $file);
            }
        }

        return $accessToken;
    }

    /** @param array<string, mixed> $values */
    public static function encodeFields(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $fields[(string) $key] = self::encodeValue($value);
        }

        return $fields;
    }

    private static function encodeValue(mixed $value): array
    {
        return match (true) {
            null === $value => ['nullValue' => null],
            is_bool($value) => ['booleanValue' => $value],
            is_int($value) => ['integerValue' => (string) $value],
            is_float($value) => ['doubleValue' => $value],
            $value instanceof \DateTimeInterface => ['timestampValue' => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z')],
            is_array($value) && array_is_list($value) && $value !== [] => ['arrayValue' => ['values' => array_map(self::encodeValue(...), $value)]],
            is_array($value) => ['mapValue' => ['fields' => (object) self::encodeFields($value)]],
            default => ['stringValue' => (string) $value],
        };
    }

    /** @return array<string, mixed> */
    public static function decodeFields(array $fields): array
    {
        $values = [];
        foreach ($fields as $key => $value) {
            $values[(string) $key] = self::decodeValue(is_array($value) ? $value : []);
        }

        return $values;
    }

    private static function decodeValue(array $value): mixed
    {
        return match (true) {
            array_key_exists('stringValue', $value) => (string) $value['stringValue'],
            array_key_exists('integerValue', $value) => (int) $value['integerValue'],
            array_key_exists('doubleValue', $value) => (float) $value['doubleValue'],
            array_key_exists('booleanValue', $value) => (bool) $value['booleanValue'],
            array_key_exists('timestampValue', $value) => (string) $value['timestampValue'],
            array_key_exists('mapValue', $value) => self::decodeFields((array) ($value['mapValue']['fields'] ?? [])),
            array_key_exists('arrayValue', $value) => array_map(static fn ($v): mixed => self::decodeValue((array) $v), (array) ($value['arrayValue']['values'] ?? [])),
            default => null,
        };
    }

    private static function time(mixed $value): int
    {
        return is_string($value) && ($t = strtotime($value)) !== false ? $t : 0;
    }
}
