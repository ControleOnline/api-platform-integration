<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Event\EntityChangedEvent;
use ControleOnline\Service\ConversationRealtimeNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Requests are live (app-community#1597/#1599): a new message, or a change of status / responsible /
 * context, is announced over the websocket right after the HTTP response (kernel.terminate). The websocket
 * server polls open "Websocket" integrations every second for connected devices, so no worker/cron is
 * involved (never execute those integrations here: that would close them before the server sends them).
 * Changes made by workers (WhatsApp/e-mail queue, menu, AI replies) are sent when each Messenger message
 * or console command ends, since those have no HTTP response. Both sides are told: the provider company (analysts, CRM) and the client's
 * companies (the customer in /support). An internal message is announced only to the provider: the customer
 * side does not even learn that it exists (api-platform-integration#684). Collected during the flush, sent after it (never inside it).
 */
class TicketRealtimeSubscriber implements EventSubscriberInterface
{
    private const TYPES = ['relationship', 'support', 'ia', 'triage'];

    /** @var array<int, array{task: Task, interaction: ?int, client: bool, public: ?int}> client = tell the customer side too */
    private array $pending = [];

    public function __construct(
        private ConversationRealtimeNotifier $realtime,
        private EntityManagerInterface $manager,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            EntityChangedEvent::class => 'onEntityChanged',
            KernelEvents::TERMINATE => ['flush', -10],
            WorkerMessageHandledEvent::class => ['flush', -10],
            WorkerMessageFailedEvent::class => ['flush', -10],
            ConsoleEvents::TERMINATE => ['flush', -10],
        ];
    }

    public function onEntityChanged(EntityChangedEvent $event): void
    {
        $entity = $event->getEntity();
        $phase = $event->getPhase();
        if ($entity instanceof TaskInteration && in_array($phase, ['postPersist', EntityChangedEvent::POST_PERSIST], true)) {
            $task = $entity->getTask();
            if ($task instanceof Task && in_array($task->getType(), self::TYPES, true) && $task->getId()) {
                $this->collect($task);
                $this->pending[$task->getId()]['interaction'] = $entity->getId();
                if ($entity->getVisibility() !== 'private') {
                    $this->pending[$task->getId()]['client'] = true;
                    $this->pending[$task->getId()]['public'] = $entity->getId();
                }
            }
        } elseif ($entity instanceof Task && in_array($phase, ['postUpdate', EntityChangedEvent::POST_UPDATE], true)) {
            if (in_array($entity->getType(), self::TYPES, true) && $entity->getId()) {
                $this->collect($entity);
                $this->pending[$entity->getId()]['client'] = true;
            }
        }
    }

    private function collect(Task $task): void
    {
        $this->pending[$task->getId()] ??= ['task' => $task, 'interaction' => null, 'client' => false, 'public' => null];
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $item) {
            try {
                $this->announce($item);
            } catch (\Throwable) {
                // Realtime is best effort: the screens also reload on their own.
            }
        }
    }

    /** @param array{task: Task, interaction: ?int, client: bool, public: ?int} $item */
    private function announce(array $item): void
    {
        $task = $item['task'];
        $event = ['event' => 'conversation_message', 'status' => 'received'];
        $provider = $task->getProvider();
        if ($provider instanceof People) {
            $this->realtime->notify($provider, $task, $event + ['interaction_id' => $item['interaction']]);
        }
        if (!$item['client']) {
            return;
        }
        $companies = [];
        foreach ($this->clientCompanies($task) as $company) {
            if ($company->getId() !== $provider?->getId()) {
                $companies[$company->getId()] = $company;
            }
        }
        foreach ($companies as $company) {
            $this->realtime->notify($company, $task, $event + ['interaction_id' => $item['public']]);
        }
    }

    /** @return list<People> the client itself (a company) or the companies the client person works for */
    private function clientCompanies(Task $task): array
    {
        $client = $task->getClient();
        if (!$client instanceof People) {
            return [];
        }
        $out = [$client];
        foreach ($this->manager->getRepository(PeopleLink::class)->findBy(['people' => $client, 'linkType' => PeopleLink::EMPLOYEE_LINK]) as $link) {
            if ($link->getCompany() instanceof People) {
                $out[] = $link->getCompany();
            }
        }

        return array_slice($out, 0, 5);
    }
}
