<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Reading and operating the Mercado Livre notifications received (api-platform-integration#436, epic #415): the topics the
 * integration understands, the events received/pending/failed (from the integration queue), retry of a failed event and the
 * reprocess of GET /missed_feeds. Topic subscription is a panel setting of the Mercado Livre application: documented, not automated.
 */
class MercadoLivreNotificationsApi
{
    public const MAX_PAGES = 5;
    public const PAGE_SIZE = 50;
    public const STATUSES = ['queued', 'processing', 'processed', 'error', 'pending'];

    public function __construct(
        private readonly MercadoLivreNotificationStore $store,
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Topics the integration knows, with how each is handled, the counts of the last days and what to mark in the panel. @return array<string, mixed> */
    public function getTopics(string $sellerId, int $days = 7): array
    {
        $days = max(1, min(30, $days));
        $counts = $this->store->countByTopic($sellerId, $this->now()->modify('-' . $days . ' days')->format('Y-m-d H:i:s'));
        $byTopic = [];
        $unknown = [];
        foreach ($counts as $topic => $perStatus) {
            $canonical = MercadoLivreNotifications::canonicalTopic($topic);
            foreach ($perStatus as $status => $n) {
                $byTopic[$canonical][$status] = ($byTopic[$canonical][$status] ?? 0) + (int) $n;
            }
            if (MercadoLivreNotifications::definition($canonical) === null) {
                $unknown[$canonical] = true;
            }
        }
        $topics = [];
        foreach (MercadoLivreNotifications::TOPICS as $topic => $definition) {
            $received = $byTopic[$topic] ?? [];
            $topics[] = [
                'topic' => $topic,
                'group' => $definition['group'],
                'label' => $definition['label'],
                'handling' => $definition['handling'],
                'recommended' => $definition['recommended'],
                'already_handled_before_436' => !empty($definition['existing']),
                'mcp_tool' => $definition['tool'],
                'received' => array_sum($received),
                'by_status' => $received,
                'seen_in_period' => $received !== [],
            ];
        }

        return [
            'success' => true,
            'period_days' => $days,
            'topics' => $topics,
            'unknown_topics_received' => array_keys($unknown),
            'panel' => MercadoLivreNotifications::GUIDE,
        ];
    }

    /**
     * Events received, newest first.
     *
     * @return array<string, mixed>
     */
    public function listEvents(string $sellerId, ?string $topic = null, ?string $status = null, bool $attentionOnly = false, ?string $since = null, int $limit = 30, int $offset = 0): array
    {
        $filters = [];
        if ($topic !== null && trim($topic) !== '') {
            $canonical = MercadoLivreNotifications::canonicalTopic($topic);
            if (MercadoLivreNotifications::definition($canonical) === null) {
                return self::invalid('invalid_topic', 'Tópico desconhecido. Veja mercadolivre_get_notification_topics.');
            }
            $filters['topics'] = array_values(array_unique(array_merge([$canonical], array_keys(array_filter(MercadoLivreNotifications::ALIASES, static fn (string $to): bool => $to === $canonical)))));
        }
        if ($status !== null && $status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                return self::invalid('invalid_status', 'status deve ser ' . implode(', ', self::STATUSES) . '.');
            }
            $filters['status'] = $status;
        }
        if ($since !== null && $since !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($since, 0, 10));
            if ($date === false || $date->format('Y-m-d') !== substr($since, 0, 10)) {
                return self::invalid('invalid_date', 'since deve ser YYYY-MM-DD.');
            }
            $filters['since'] = $date->format('Y-m-d H:i:s');
        }
        $filters['attention'] = $attentionOnly;
        $limit = max(1, min(100, $limit));
        $offset = max(0, min(100000, $offset));
        $rows = $this->store->search($sellerId, $filters, $limit + 1, $offset);
        $more = count($rows) > $limit;
        $events = array_map([self::class, 'describe'], array_slice($rows, 0, $limit));

        return ['success' => true, 'events' => $events, 'count' => count($events), 'has_more' => $more, 'offset' => $offset];
    }

    /** @return array<string, mixed> */
    public function getEvent(string $sellerId, mixed $id): array
    {
        if (!self::validId($id)) {
            return self::invalid('invalid_event_id', 'event_id inválido.');
        }
        $row = $this->store->find($sellerId, (int) $id);
        if ($row === null) {
            return ['success' => false, 'error' => 'event_not_found', 'message' => 'Evento não encontrado.'];
        }

        return ['success' => true, 'event' => self::describe($row)];
    }

    /** Puts a failed event back in the queue (status error only). Answers before/after. @return array<string, mixed> */
    public function retryEvent(string $sellerId, mixed $id): array
    {
        if (!self::validId($id)) {
            return self::invalid('invalid_event_id', 'event_id inválido.');
        }
        $before = $this->store->find($sellerId, (int) $id);
        if ($before === null) {
            return ['success' => false, 'error' => 'event_not_found', 'message' => 'Evento não encontrado.'];
        }
        if ($before['status'] !== 'error') {
            return ['success' => false, 'error' => 'event_not_failed', 'message' => 'Só eventos com falha (status error) voltam para a fila.', 'before' => self::describe($before)];
        }
        $this->store->reopen($sellerId, (int) $id);
        $after = $this->store->find($sellerId, (int) $id);
        $this->logger?->info('Mercado Livre notification re-queued', ['event_id' => (int) $id, 'topic' => self::describe($before)['topic']]);

        return ['success' => true, 'before' => self::describe($before), 'after' => $after === null ? null : self::describe($after)];
    }

    /** Notifications Mercado Livre could not deliver (no HTTP 200 after 8 tries; kept 2 days). Read-only. @return array<string, mixed> */
    public function getMissedFeeds(People $provider, string $sellerId, string $appId, ?string $topic = null, int $limit = self::PAGE_SIZE, int $offset = 0): array
    {
        $page = $this->fetchMissed($provider, $appId, $topic, max(1, min(self::PAGE_SIZE, $limit)), max(0, $offset));
        if (!$page['ok']) {
            return $page['error'];
        }
        $mine = [];
        $others = 0;
        foreach ($page['messages'] as $message) {
            $note = MercadoLivreNotifications::parse($message);
            if ($note['user_id'] !== '' && $note['user_id'] !== $sellerId) {
                ++$others;
                continue;
            }
            $mine[] = ['topic' => $note['topic'], 'resource' => $note['resource'], 'attempts' => $note['attempts'], 'sent' => $note['sent'], 'received' => $note['received'], 'key' => $note['key']];
        }

        return ['success' => true, 'missed' => $mine, 'count' => count($mine), 'other_sellers' => $others, 'total' => $page['total'], 'offset' => $offset];
    }

    /**
     * Passes the missed notifications of the seller through the same queue as the webhook (idempotent: what was already received is
     * not duplicated). Up to MAX_PAGES pages per call; the answer says if there is more to run again.
     *
     * @return array<string, mixed>
     */
    public function reprocessMissedFeeds(People $provider, string $sellerId, string $appId, ?string $topic = null): array
    {
        $queued = 0;
        $duplicates = 0;
        $others = 0;
        $invalid = 0;
        $offset = 0;
        $more = false;
        for ($i = 0; $i < self::MAX_PAGES; ++$i) {
            $page = $this->fetchMissed($provider, $appId, $topic, self::PAGE_SIZE, $offset);
            if (!$page['ok']) {
                return ['queued' => $queued, 'duplicates' => $duplicates] + $page['error'];
            }
            foreach ($page['messages'] as $message) {
                $note = MercadoLivreNotifications::parse($message);
                if (!MercadoLivreNotifications::isValid($note)) {
                    ++$invalid;
                    continue;
                }
                if ($note['user_id'] !== '' && $note['user_id'] !== $sellerId) {
                    ++$others;
                    continue;
                }
                $result = $this->store->ingest($message);
                $result['duplicate'] ? ++$duplicates : ++$queued;
            }
            $count = count($page['messages']);
            $offset += $count;
            $more = $count >= self::PAGE_SIZE && ($page['total'] === null || $offset < $page['total']);
            if (!$more) {
                break;
            }
        }
        $this->logger?->info('Mercado Livre missed feeds reprocessed', ['queued' => $queued, 'duplicates' => $duplicates, 'other_sellers' => $others, 'topic' => $topic]);

        return ['success' => true, 'queued' => $queued, 'duplicates' => $duplicates, 'other_sellers' => $others, 'invalid' => $invalid, 'has_more' => $more, 'note' => 'Os eventos entram na fila de integração e são processados pelo worker; acompanhe em mercadolivre_list_notifications.'];
    }

    /** Deletes processed events and old failures (routine). @return array<string, mixed> */
    public function cleanup(int $processedDays = 3, int $keptDays = 30): array
    {
        $now = $this->now();
        $deleted = $this->store->cleanup($now->modify('-' . max(3, $processedDays) . ' days'), $now->modify('-' . max(7, $keptDays) . ' days'));

        return ['deleted' => $deleted];
    }

    /**
     * One row of the queue as an event.
     *
     * @param array{id: int, retry: int, created_at: string, status: string, real_status: string, body: string, headers: ?string} $row
     * @return array<string, mixed>
     */
    public static function describe(array $row): array
    {
        $body = json_decode($row['body'], true);
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : (is_array($body) ? $body : []);
        $headers = json_decode((string) $row['headers'], true);
        $webhook = is_array($headers['webhook'] ?? null) ? $headers['webhook'] : (is_array($body['__webhook'] ?? null) ? $body['__webhook'] : []);
        $note = MercadoLivreNotifications::parse($payload, $webhook);
        $reaction = is_array($webhook['reaction'] ?? null) ? $webhook['reaction'] : null;

        return [
            'id' => (int) $row['id'],
            'topic' => $note['topic'],
            'actions' => $note['actions'],
            'resource' => $note['resource'],
            'status' => $row['status'],
            'retries' => (int) $row['retry'],
            'attempts_at_ml' => $note['attempts'],
            'received_at' => $webhook['received_at'] ?? $row['created_at'],
            'event_time' => $note['received'],
            'handling' => MercadoLivreNotifications::handling($note['topic']),
            'attention' => $reaction !== null ? (bool) ($reaction['attention'] ?? false) : null,
            'summary' => $reaction['summary'] ?? null,
            'tool' => $reaction['tool'] ?? null,
            'tool_args' => $reaction['tool_args'] ?? null,
            'detail' => $reaction['detail'] ?? null,
            'processed_at' => $reaction['at'] ?? null,
        ];
    }

    /** @return array{ok: bool, messages: list<array<string, mixed>>, total: ?int, error: array<string, mixed>} */
    private function fetchMissed(People $provider, string $appId, ?string $topic, int $limit, int $offset): array
    {
        if (preg_match('/^\d{1,20}$/', $appId) !== 1) {
            return ['ok' => false, 'messages' => [], 'total' => null, 'error' => self::invalid('app_not_configured', 'O id da aplicação do Mercado Livre (app_id) não está configurado.')];
        }
        $query = ['app_id' => $appId, 'limit' => $limit, 'offset' => $offset];
        if ($topic !== null && trim($topic) !== '') {
            $canonical = MercadoLivreNotifications::canonicalTopic($topic);
            if (MercadoLivreNotifications::definition($canonical) === null) {
                return ['ok' => false, 'messages' => [], 'total' => null, 'error' => self::invalid('invalid_topic', 'Tópico desconhecido. Veja mercadolivre_get_notification_topics.')];
            }
            $query['topic'] = $canonical;
        }
        $response = $this->client->sendCommunication('GET', '/missed_feeds', $query, null, $provider);
        $status = (int) ($response['status'] ?? 0);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        if ($status < 200 || $status >= 300) {
            $this->logger?->warning('Mercado Livre missed_feeds failed', ['http_status' => $status]);

            return ['ok' => false, 'messages' => [], 'total' => null, 'error' => MercadoLivreListingService::sanitizeError($status, $body, 'missed_feeds')];
        }
        $rows = $body['messages'] ?? $body['results'] ?? $body['feeds'] ?? (array_is_list($body) ? $body : []);
        $messages = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
        $total = isset($body['paging']['total']) ? (int) $body['paging']['total'] : null;

        return ['ok' => true, 'messages' => $messages, 'total' => $total, 'error' => []];
    }

    private static function validId(mixed $id): bool
    {
        return (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,18}$/', trim($id)) === 1);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
    }

    /** @return array<string, mixed> */
    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }
}
