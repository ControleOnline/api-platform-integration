<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Listener\TicketPushSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The AI takes back a request pending with a person (api-platform-mcp#214).
 *
 * Settings per company (TicketAttendanceService::resumeSettings, front: Atendimento):
 * minutes waiting unanswered (default 30) or N customer messages in a row without a
 * company answer (default 2), whichever comes first. On the time limit the configured
 * escalation people (default: company admins — Luiz, Leandro and Alexandre in the main
 * company) also get a clear push with the direct link, even when the request is not theirs.
 * The first push stays with the responsible person (TicketPushSubscriber, on the message).
 *
 * Entry points: onCustomerMessage() (message count / already waiting, from the router)
 * and run() (every minute maintenance routine, for the waiting-time limit).
 */
class TicketAiResumeService
{
    public const ROUTINE_KEY = 'ticket_ai_resume';

    public function __construct(
        private EntityManagerInterface $manager,
        private TicketAttendanceService $attendance,
        private TicketRulesService $ticketRules,
        private IntegrationService $integrationService,
        private ?TicketPushService $ticketPush = null,
        private ?TicketPushSubscriber $ticketPushSubscriber = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * A customer message just landed on a human-pending request: resume now when the
     * configured message count (or the waiting time) is reached. The router queues the
     * AI answer right after, because aiAgent is set here.
     */
    public function onCustomerMessage(TaskInteration $interaction, People $company): bool
    {
        try {
            $task = $interaction->getTask();
            if (!$this->eligible($task, $company)) {
                return false;
            }
            $streak = $this->unansweredStreak($task);
            $settings = $this->attendance->resumeSettings($company);
            if (!TicketAttendanceService::shouldResume(count($streak), $streak[0]?->getCreatedAt(), $settings)) {
                return false;
            }
            $this->resume($task, $company, $settings, $streak, queue: false);

            return true;
        } catch (\Throwable $e) {
            // Never break receiving the customer's message.
            $this->logger?->warning('AI resume on customer message failed.', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Waiting-time sweep (maintenance routine, every minute): human-pending requests
     * whose first unanswered customer message is older than the configured minutes.
     *
     * @return array{checked: int, resumed: list<int>, escalated: int}
     */
    public function run(?\DateTimeInterface $now = null): array
    {
        $now ??= new \DateTime();
        $tasks = $this->manager->createQueryBuilder()->select('t')->from(Task::class, 't')
            ->innerJoin('t.taskStatus', 's')
            ->where('t.type IN (:types) AND (t.aiAgent IS NULL OR t.aiAgent = :empty)')
            ->andWhere('s.realStatus IN (:open)')
            ->setParameter('types', TicketRulesService::TYPES)
            ->setParameter('empty', '')
            ->setParameter('open', ['open', 'pending'])
            ->orderBy('t.alterDate', 'ASC')->setMaxResults(200)
            ->getQuery()->getResult();

        $resumed = [];
        $escalated = 0;
        foreach ($tasks as $task) {
            if (!$task instanceof Task || TaskInterationService::isInternalChat($task)) {
                continue;
            }
            $company = $task->getProvider();
            if (!$company instanceof People || !$this->eligible($task, $company)) {
                continue;
            }
            $settings = $this->attendance->resumeSettings($company);
            if ($settings['minutes'] <= 0) {
                continue;
            }
            $streak = $this->unansweredStreak($task);
            $firstAt = $streak[0]?->getCreatedAt();
            if ($streak === [] || $firstAt === null
                || $now->getTimestamp() - $firstAt->getTimestamp() < $settings['minutes'] * 60) {
                continue;
            }
            $escalated += $this->resume($task, $company, $settings, $streak, queue: true, now: $now);
            $resumed[] = (int) $task->getId();
        }

        return ['checked' => count($tasks), 'resumed' => $resumed, 'escalated' => $escalated];
    }

    private function eligible(?Task $task, People $company): bool
    {
        if (!$task instanceof Task || !TicketRulesService::isTicket($task) || $task->getAiAgent()) {
            return false;
        }
        $status = $task->getTaskStatus();
        if ($status && !in_array((string) $status->getRealStatus(), ['open', 'pending'], true)) {
            return false;
        }

        return $this->attendance->companyHasAi($company);
    }

    /**
     * Customer public messages since the last public company answer, oldest first.
     * Private notes and the AI's own internal notes do not count as an answer.
     *
     * @return list<TaskInteration>
     */
    public function unansweredStreak(Task $task): array
    {
        $rows = $this->manager->getRepository(TaskInteration::class)->findBy(
            ['task' => $task, 'visibility' => 'public', 'type' => 'comment'],
            ['id' => 'DESC'],
            50,
        );
        $streak = [];
        foreach ($rows as $row) {
            if (!$row instanceof TaskInteration) {
                continue;
            }
            $author = $row->getRegisteredBy();
            if ($author instanceof People && $this->ticketRules->isCustomerSide($task, $author)) {
                $streak[] = $row;
                continue;
            }
            break;
        }

        return array_reverse($streak);
    }

    /**
     * @param array{minutes: int, messages: int, escalation_people: list<int>} $settings
     * @param list<TaskInteration> $streak
     * @return int pushes delivered to escalation people (0 when not due / no push service)
     */
    private function resume(Task $task, People $company, array $settings, array $streak, bool $queue, ?\DateTimeInterface $now = null): int
    {
        $now ??= new \DateTime();
        $first = $streak[0] ?? null;
        $waitingMinutes = $first ? intdiv(max(0, $now->getTimestamp() - $first->getCreatedAt()->getTimestamp()), 60) : 0;

        $responsible = $task->getTaskFor();
        $task->setAiAgent('auto');
        // Same rule as "Acionar IA": the AI is the responsible now; an opportunity keeps its salesman.
        if ($task->getType() !== TicketRulesService::RELATIONSHIP) {
            $task->setTaskFor(null);
        }
        $task->setAlterDate(new \DateTime('now'));
        $note = new TaskInteration();
        $note->setTask($task);
        $note->setRegisteredBy($company);
        $note->setType('comment');
        $note->setVisibility('private');
        $note->setBody(sprintf(
            '[IA reassumiu] Chamado pendente com humano: %d mensagem(ns) do cliente sem resposta, aguardando há %d min (config: %d min ou %d mensagens).',
            count($streak),
            $waitingMinutes,
            $settings['minutes'],
            $settings['messages'],
        ));
        $note->setStatus('done');
        $note->setRead(0);
        $note->setNotified(0);
        $this->manager->persist($note);
        $this->manager->flush();

        if ($queue && $first !== null) {
            $last = $streak[count($streak) - 1];
            $this->integrationService->addIntegration((string) json_encode([
                'action' => 'mcp_chat',
                'channel' => 'customer',
                'trigger' => 'customer',
                'task_id' => $task->getId(),
                'interaction_id' => $last->getId(),
                'company_id' => $company->getId(),
                'provider' => null,
            ], JSON_UNESCAPED_UNICODE), 'McpChat', null, null, $company);
        }

        // Escalation only on the time limit, not on an early message-count resume.
        if ($settings['minutes'] <= 0 || $waitingMinutes < $settings['minutes'] || $this->ticketPush === null) {
            return 0;
        }
        $recipients = $settings['escalation_people'];
        if ($recipients === [] && $this->ticketPushSubscriber !== null) {
            $recipients = array_map(
                static fn (People $people): int => (int) $people->getId(),
                $this->ticketPushSubscriber->admins($company),
            );
        }
        $clientId = (int) $task->getClient()?->getId();
        $recipients = array_values(array_filter($recipients, static fn (int $id): bool => $id > 0 && $id !== $clientId));
        if ($recipients === []) {
            return 0;
        }

        return $this->ticketPush->send(
            $recipients,
            sprintf('Chamado sem resposta há %d minutos', $waitingMinutes),
            self::escalationText($task, $first, $waitingMinutes, $responsible),
            (int) $task->getId(),
            'ticketEscalation',
            (string) $task->getType(),
        );
    }

    /** Clear escalation text (Luiz, 17/12 20:52): who, when, responsible, how long. Link rides in the push. */
    public static function escalationText(Task $task, ?TaskInteration $firstUnanswered, int $waitingMinutes, ?People $responsible = null): string
    {
        $client = $task->getClient();
        $clientName = $client instanceof People ? trim((string) ($client->getAlias() ?: $client->getName())) : '';
        $responsible ??= $task->getTaskFor();
        $responsibleName = $responsible instanceof People
            ? trim((string) ($responsible->getAlias() ?: $responsible->getName()))
            : '';
        $sentAt = $firstUnanswered?->getCreatedAt() ?? $task->getCreatedAt();

        return sprintf(
            'Chamado #%d de %s enviado às %s, responsável %s não respondeu nos últimos %d minutos. A IA reassumiu o atendimento. Toque para abrir o chamado.',
            (int) $task->getId(),
            $clientName !== '' ? $clientName : 'cliente',
            $sentAt instanceof \DateTimeInterface ? $sentAt->format('H:i') : '--:--',
            $responsibleName !== '' ? $responsibleName : 'sem responsável definido',
            $waitingMinutes,
        );
    }
}
