<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Delivery ticks of the messages sent to the customer (app-community#1783).
 * - sent(): the WhatsApp message id (wamid) returned by Meta is stored on the interaction, status "sent";
 * - apply(): Meta's status webhook moves it forward (sent -> delivered -> read; failed at any time) and
 *   the request screens refresh live.
 * Plain SQL on task_interations (external_id, delivery_status); best effort, never breaks the flow.
 */
class WhatsAppDeliveryStatusService
{
    public const RANK = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    public function __construct(
        private EntityManagerInterface $manager,
        private ?ConversationRealtimeNotifier $realtime = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function sent(int $interactionId, string $wamid): void
    {
        if ($interactionId <= 0 || trim($wamid) === '') {
            return;
        }
        try {
            $this->manager->getConnection()->executeStatement(
                "UPDATE task_interations SET external_id = ?, delivery_status = COALESCE(delivery_status, 'sent') WHERE id = ?",
                [trim($wamid), $interactionId],
            );
        } catch (\Throwable $e) {
            $this->logger?->notice('WhatsApp delivery: message id not stored.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{id: string, status: string}> $statuses
     * @return int interactions updated
     */
    public function apply(array $statuses): int
    {
        $updated = 0;
        foreach ($statuses as $status) {
            $wamid = trim((string) ($status['id'] ?? ''));
            $state = strtolower(trim((string) ($status['status'] ?? '')));
            if ($wamid === '' || !isset(self::RANK[$state])) {
                continue;
            }
            try {
                $db = $this->manager->getConnection();
                $row = $db->fetchAssociative('SELECT id, task_id, delivery_status FROM task_interations WHERE external_id = ? LIMIT 1', [$wamid]);
                if (!$row || !self::advances($row['delivery_status'] ?? null, $state)) {
                    continue;
                }
                $db->executeStatement('UPDATE task_interations SET delivery_status = ? WHERE id = ?', [$state, (int) $row['id']]);
                $updated++;
                $this->refresh((int) $row['task_id'], (int) $row['id'], $state);
            } catch (\Throwable $e) {
                $this->logger?->notice('WhatsApp delivery status not applied.', ['error' => $e->getMessage()]);
            }
        }

        return $updated;
    }

    /** Only forward (sent < delivered < read); "failed" always wins; never back. */
    public static function advances(?string $current, string $next): bool
    {
        if (!isset(self::RANK[$next])) {
            return false;
        }
        if ($current === null || $current === '' || !isset(self::RANK[$current])) {
            return true;
        }

        return $current !== 'failed' && self::RANK[$next] > self::RANK[$current];
    }

    private function refresh(int $taskId, int $interactionId, string $state): void
    {
        if (!$this->realtime) {
            return;
        }
        $task = $this->manager->getRepository(Task::class)->find($taskId);
        $company = $task?->getProvider();
        if ($task instanceof Task && $company instanceof People) {
            $this->realtime->notify($company, $task, [
                'event' => 'conversation_message',
                'status' => 'updated',
                'interaction_id' => $interactionId,
                'delivery_status' => $state,
            ]);
        }
    }
}
