<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Event\EntityChangedEvent;
use ControleOnline\Message\SendTicketPushMessage;
use ControleOnline\Service\TicketRulesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Request pushes (app-community#1598), relationship and support:
 * - new message (api-platform-integration#684): the responsible person hears of everything someone else writes,
 *   public or private; the customer (requester) hears of public answers only, never of a private note. While the
 *   AI attends the request the AI is the responsible: nobody of the company is warned;
 * - responsible changed: the responsible person;
 * - new request (created, escalated by the AI from an /ai chat, or out of the triage menu): the responsible
 *   person, whoever answers that context and the company's owners/directors/managers/admins
 *   (api-platform-integration#267). The first message of that request does not repeat the warning;
 * - customer contacts (types ia/triage, the /ia tab): a new contact and a customer message while no AI attends
 *   it reach the responsible person, else whoever answers support and the company's admins. The internal /ai
 *   chat (announce channel mcp) never pushes.
 */
class TicketPushSubscriber implements EventSubscriberInterface
{
    /** Link types of the people who run the company: they hear of every new request. */
    public const ADMIN_LINKS = ['owner', 'director', 'manager', 'admin'];

    /** Customer conversations still with the AI or in the department menu (the /ia tab). */
    public const CONTACT_TYPES = ['ia', 'triage'];

    /** Who got "Novo chamado" is not warned again by the first message of the request within this window. */
    private const DEDUP_SECONDS = 120;

    /** @var array<int, array{at: int, ids: array<int, true>}> task id => people who just got "Novo chamado" */
    private array $recent = [];

    public function __construct(
        private MessageBusInterface $bus,
        private TicketRulesService $ticketRules,
        private TokenStorageInterface $tokenStorage,
        private ?EntityManagerInterface $manager = null,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [EntityChangedEvent::class => 'onEntityChanged'];
    }

    public function onEntityChanged(EntityChangedEvent $event): void
    {
        try {
            $entity = $event->getEntity();
            $phase = $event->getPhase();
            if ($entity instanceof TaskInteration && in_array($phase, ['postPersist', EntityChangedEvent::POST_PERSIST], true)) {
                $this->onMessage($entity);
            } elseif ($entity instanceof Task && in_array($phase, ['postPersist', EntityChangedEvent::POST_PERSIST], true)) {
                if (self::isContact($entity)) {
                    $this->onNewContact($entity);
                } else {
                    $this->onNewTicket($entity, $entity->getRegisteredBy());
                }
            } elseif ($entity instanceof Task && in_array($phase, ['postUpdate', EntityChangedEvent::POST_UPDATE], true)) {
                $old = $event->getOldEntity();
                if ($old instanceof Task && !TicketRulesService::isTicket($old) && TicketRulesService::isTicket($entity)) {
                    // An /ai chat escalated by the AI, or a customer who chose the context in the menu
                    // (app-community#1764): for the company this is a new request.
                    $this->onNewTicket($entity, $this->me());
                } elseif ($old instanceof Task && $old->getTaskFor()?->getId() !== $entity->getTaskFor()?->getId()) {
                    $this->onResponsible($entity, $this->me(), 'Chamado atribuído a você');
                }
            }
        } catch (\Throwable) {
            // Push is best effort: never break the request that changed the ticket.
        }
    }

    /** A customer conversation of the /ia tab (not the internal /ai chat). */
    public static function isContact(?Task $task): bool
    {
        if (!$task instanceof Task || !in_array($task->getType(), self::CONTACT_TYPES, true)) {
            return false;
        }
        $announce = $task->getAnnounce(true);

        return !(is_array($announce) && ($announce['channel'] ?? null) === 'mcp');
    }

    /** Who hears of a contact: the responsible person, else whoever answers support and the company's admins. */
    private function contactRecipients(Task $task): array
    {
        if ($task->getTaskFor()) {
            return [$task->getTaskFor()];
        }
        $company = $task->getProvider();
        if (!$company instanceof People) {
            return [];
        }

        return array_merge($this->ticketRules->responders($company, TicketRulesService::SUPPORT), $this->admins($company));
    }

    private function onNewContact(Task $task): void
    {
        $client = $task->getClient();
        $recipients = array_filter(
            $this->contactRecipients($task),
            static fn($people) => $people instanceof People && $people->getId() !== $client?->getId(),
        );
        $this->dispatch($task, $recipients, $task->getRegisteredBy(), 'Novo contato', $this->label($task), true, true);
    }

    /** The AI answers this conversation: nobody of the company is waited for. */
    private static function aiAttends(Task $task): bool
    {
        return trim((string) $task->getAiAgent()) !== '';
    }

    /** A customer message in a contact no AI attends: the company hears of it (the attendants' own replies do not push). */
    private function onContactMessage(TaskInteration $interaction): void
    {
        $task = $interaction->getTask();
        $author = $interaction->getRegisteredBy();
        if ($interaction->getType() !== 'comment' || self::aiAttends($task) || !$author instanceof People
            || !$this->ticketRules->isCustomerSide($task, $author)) {
            return;
        }
        $from = $author->getAlias() ?: $author->getName();
        $body = trim((string) $interaction->getBody());
        $body = $body !== '' ? mb_substr($body, 0, 140) : ($interaction->getFile() ? 'Anexo' : 'Nova mensagem');
        $this->dispatch($task, $this->contactRecipients($task), $author, trim($from . ' · ' . $this->label($task), ' ·'), $body, true);
    }

    private function onMessage(TaskInteration $interaction): void
    {
        $task = $interaction->getTask();
        if (self::isContact($task)) {
            $this->onContactMessage($interaction);

            return;
        }
        if (!TicketRulesService::isTicket($task) || $interaction->getType() !== 'comment') {
            return;
        }
        $author = $interaction->getRegisteredBy();
        $recipients = [];
        if (!self::aiAttends($task)) {
            $recipients = [$task->getTaskFor()];
            // No responsible yet (e.g. a WhatsApp message and no responder configured for the rule):
            // whoever may answer that context is warned, so the customer is never left unseen.
            if (!$task->getTaskFor() && $task->getProvider() && $author instanceof People
                && $this->ticketRules->isCustomerSide($task, $author)) {
                $recipients = $this->ticketRules->responders($task->getProvider(), (string) $task->getType());
            }
        }
        if ($interaction->getVisibility() !== 'private') {
            $recipients[] = $this->requester($task);
        }
        $from = $author instanceof People ? ($author->getAlias() ?: $author->getName()) : '';
        $body = trim((string) $interaction->getBody());
        $body = $body !== '' ? mb_substr($body, 0, 140) : ($interaction->getFile() ? 'Anexo' : 'Nova mensagem');

        // The first message of a new request: who got "Novo chamado" a moment ago is not warned twice.
        $this->dispatch($task, $recipients, $author, trim($from . ' · ' . $this->label($task), ' ·'), $body, true);
    }

    private function onResponsible(Task $task, ?People $author, string $title): void
    {
        if (!TicketRulesService::isTicket($task) || !$task->getTaskFor()) {
            return;
        }
        $this->dispatch($task, [$task->getTaskFor()], $author, $title, $this->label($task));
    }

    /**
     * New request: the responsible person (if any), whoever answers the context and the company's admins.
     * Never the author; the requester (customer side) is not warned of its own request.
     */
    private function onNewTicket(Task $task, ?People $author): void
    {
        if (!TicketRulesService::isTicket($task)) {
            return;
        }
        $label = $this->label($task);
        if ($task->getTaskFor()) {
            $this->dispatch($task, [$task->getTaskFor()], $author, 'Novo chamado para você', $label, false, true);
        }
        $company = $task->getProvider();
        if (!$company instanceof People) {
            return;
        }
        $requester = $this->requester($task);
        $recipients = array_filter(
            array_merge($this->ticketRules->responders($company, (string) $task->getType()), $this->admins($company)),
            static fn($people) => $people instanceof People && $people->getId() !== $requester?->getId(),
        );
        $this->dispatch($task, $recipients, $author, 'Novo chamado', $label, true, true);
    }

    /**
     * People linked to the company as owner, director, manager or admin (enabled links only).
     *
     * @return list<People>
     */
    public function admins(People $company): array
    {
        if (!$this->manager) {
            return [];
        }
        $people = [];
        foreach ($this->manager->getRepository(PeopleLink::class)->findBy(['company' => $company, 'linkType' => self::ADMIN_LINKS]) as $link) {
            $person = $link->getPeople();
            if ($person instanceof People && $person->getId() && (bool) $link->getEnabled()) {
                $people[(int) $person->getId()] = $person;
            }
        }

        return array_values($people);
    }

    /** The customer: whoever opened the request from the customer side, else the client itself. */
    private function requester(Task $task): ?People
    {
        $opener = $task->getRegisteredBy();
        if ($opener instanceof People && $this->ticketRules->isCustomerSide($task, $opener)) {
            return $opener;
        }

        return $task->getClient();
    }

    /**
     * @param array<People|null> $recipients
     * @param bool $skipWarned leave out whoever got "Novo chamado" for this request in the last DEDUP_SECONDS
     * @param bool $remember   this is a "Novo chamado" warning: remember who got it
     */
    private function dispatch(Task $task, array $recipients, ?People $author, string $title, string $body, bool $skipWarned = false, bool $remember = false): void
    {
        $taskId = (int) $task->getId();
        if ($taskId <= 0) {
            return;
        }
        $now = time();
        foreach ($this->recent as $id => $entry) {
            if ($now - $entry['at'] > self::DEDUP_SECONDS) {
                unset($this->recent[$id]);
            }
        }
        $warned = $this->recent[$taskId]['ids'] ?? [];
        $skip = $skipWarned ? $warned : [];
        $ids = [];
        foreach ($recipients as $people) {
            $id = $people instanceof People ? (int) $people->getId() : 0;
            if ($id > 0 && $id !== (int) $author?->getId() && !isset($skip[$id])) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }
        if ($remember) {
            $this->recent[$taskId] = ['at' => $now, 'ids' => $warned + array_fill_keys(array_keys($ids), true)];
        }
        $this->bus->dispatch(new SendTicketPushMessage(array_values($ids), $title, $body, $taskId, 'ticket', (string) $task->getType()));
    }

    private function label(Task $task): string
    {
        return '#' . $task->getId() . ' ' . mb_substr((string) $task->getName(), 0, 60);
    }

    private function me(): ?People
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
    }
}
