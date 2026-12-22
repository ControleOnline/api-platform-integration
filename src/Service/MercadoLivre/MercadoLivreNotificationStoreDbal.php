<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\WebhookCaptureService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The notifications of Mercado Livre are rows of the `integration` table (queue WebhookCapture, provider MercadoLivre): the webhook
 * stores them, Symfony Messenger processes them, this class reads them, re-queues a failed one and cleans the old ones
 * (api-platform-integration#436; rule agents-brain-community#605: no table of its own).
 */
class MercadoLivreNotificationStoreDbal implements MercadoLivreNotificationStore
{
    private const FROM = <<<SQL
        FROM integration i
        JOIN status s ON s.id = i.queue_status_id
        WHERE i.queue_name = :queue
          AND i.headers LIKE :provider
    SQL;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly IntegrationService $integrationService,
        private readonly WebhookCaptureService $webhookCaptureService,
    ) {
    }

    public function search(string $sellerId, array $filters, int $limit, int $offset): array
    {
        [$where, $params, $types] = $this->conditions($sellerId, $filters);
        $sql = 'SELECT i.id, i.retry, i.created_at, i.body, i.headers, s.status AS status_name, s.real_status ' . self::FROM . $where
            . ' ORDER BY i.id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);

        return array_map([self::class, 'row'], $this->connection()->fetchAllAssociative($sql, $params, $types));
    }

    public function countByTopic(string $sellerId, string $since): array
    {
        [$where, $params, $types] = $this->conditions($sellerId, ['since' => $since]);
        $sql = "SELECT LOWER(JSON_UNQUOTE(JSON_EXTRACT(i.body, '$.payload.topic'))) AS topic, s.status AS status_name, s.real_status, COUNT(*) AS total "
            . self::FROM . $where . ' GROUP BY topic, s.status, s.real_status';
        $out = [];
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $r) {
            $status = self::status((string) $r['status_name'], (string) $r['real_status']);
            $topic = (string) ($r['topic'] ?? '');
            $out[$topic][$status] = ($out[$topic][$status] ?? 0) + (int) $r['total'];
        }

        return $out;
    }

    public function find(string $sellerId, int $id): ?array
    {
        [$where, $params, $types] = $this->conditions($sellerId, []);
        $row = $this->connection()->fetchAssociative(
            'SELECT i.id, i.retry, i.created_at, i.body, i.headers, s.status AS status_name, s.real_status ' . self::FROM . $where . ' AND i.id = :id',
            $params + ['id' => $id],
            $types
        );

        return $row === false ? null : self::row($row);
    }

    public function reopen(string $sellerId, int $id): bool
    {
        $row = $this->find($sellerId, $id);
        if ($row === null || $row['status'] !== 'error') {
            return false;
        }

        return $this->integrationService->reopen($id);
    }

    public function ingest(array $payload): array
    {
        $request = Request::create('/oauth/mercadolivre/notifications', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $before = $this->integrationService->findRecentIntegrationIdByWebhookEvent(
            MercadoLivreNotifications::QUEUE,
            MercadoLivreNotifications::parse($payload)['key']
        );
        $integration = $this->webhookCaptureService->capture($request, MercadoLivreNotifications::PROVIDER);

        return ['id' => $integration->getId(), 'duplicate' => $before !== null];
    }

    public function cleanup(\DateTimeInterface $processedBefore, \DateTimeInterface $keptBefore): int
    {
        $base = ' FROM integration i JOIN status s ON s.id = i.queue_status_id WHERE i.queue_name = :queue AND i.headers LIKE :provider';
        $deleted = 0;
        // Processed events that need nobody are gone after a few days (longer than the 72 h of the duplicate check and the 2 days of missed_feeds).
        $deleted += (int) $this->connection()->executeStatement(
            'DELETE i' . $base . " AND s.real_status = 'closed' AND i.created_at < :processed"
            . " AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(i.headers, '$.webhook.reaction.attention')), 'false') <> 'true'",
            ['queue' => MercadoLivreNotifications::QUEUE, 'provider' => '%"provider":"MercadoLivre"%', 'processed' => $processedBefore->format('Y-m-d H:i:s')]
        );
        // The rest (needing attention, failed, never processed) stays for the longer period.
        $deleted += (int) $this->connection()->executeStatement(
            'DELETE i' . $base . ' AND i.created_at < :kept',
            ['queue' => MercadoLivreNotifications::QUEUE, 'provider' => '%"provider":"MercadoLivre"%', 'kept' => $keptBefore->format('Y-m-d H:i:s')]
        );

        return $deleted;
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function conditions(string $sellerId, array $filters): array
    {
        $where = " AND JSON_UNQUOTE(JSON_EXTRACT(i.body, '$.payload.user_id')) = :seller";
        $params = ['queue' => MercadoLivreNotifications::QUEUE, 'provider' => '%"provider":"MercadoLivre"%', 'seller' => $sellerId];
        $types = [];
        if (!empty($filters['topics'])) {
            $where .= " AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(i.body, '$.payload.topic'))) IN (:topics)";
            $params['topics'] = $filters['topics'];
            $types['topics'] = ArrayParameterType::STRING;
        }
        if (!empty($filters['since'])) {
            $where .= ' AND i.created_at >= :since';
            $params['since'] = $filters['since'];
        }
        $where .= match ($filters['status'] ?? '') {
            'queued' => " AND s.real_status = 'open'",
            'processing' => " AND s.real_status = 'pending' AND s.status = 'processing'",
            'error' => " AND s.real_status = 'pending' AND s.status = 'error'",
            'processed' => " AND s.real_status = 'closed'",
            'pending' => " AND s.real_status <> 'closed'",
            default => '',
        };
        if (!empty($filters['attention'])) {
            $where .= " AND JSON_UNQUOTE(JSON_EXTRACT(i.headers, '$.webhook.reaction.attention')) = 'true'";
        }

        return [$where, $params, $types];
    }

    /** @param array<string, mixed> $r @return array{id: int, retry: int, created_at: string, status: string, real_status: string, body: string, headers: ?string} */
    private static function row(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'retry' => (int) $r['retry'],
            'created_at' => (string) $r['created_at'],
            'status' => self::status((string) $r['status_name'], (string) $r['real_status']),
            'real_status' => (string) $r['real_status'],
            'body' => (string) $r['body'],
            'headers' => $r['headers'] === null ? null : (string) $r['headers'],
        ];
    }

    private static function status(string $status, string $real): string
    {
        return match (true) {
            $real === 'closed' => 'processed',
            $real === 'open' => 'queued',
            $status === 'error' => 'error',
            default => 'processing',
        };
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager->getConnection();
    }
}
