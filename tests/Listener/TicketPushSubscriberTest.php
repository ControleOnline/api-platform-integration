<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Event\EntityChangedEvent;
use ControleOnline\Listener\TicketPushSubscriber;
use ControleOnline\Message\SendTicketPushMessage;
use ControleOnline\Service\TicketRulesService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** New requests reach the responsible, the responders and the company admins (api-platform-integration#267). */
final class TicketPushSubscriberTest extends TestCase
{
    /** @var list<SendTicketPushMessage> */
    private array $sent = [];

    public function testNewRequestWithoutResponsibleWarnsRespondersAndAdminsButNotTheAuthor(): void
    {
        $company = $this->people(1);
        $author = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7), $author]);
        $task = $this->task(900, 'support', $company, $author, $author);

        $subscriber->onEntityChanged(new EntityChangedEvent($task, EntityChangedEvent::POST_PERSIST));

        self::assertCount(1, $this->sent);
        self::assertSame('Novo chamado', $this->sent[0]->title);
        self::assertSame([20, 7], $this->sent[0]->peopleIds);
        self::assertSame(900, $this->sent[0]->taskId);
    }

    public function testResponsibleGetsItsOwnTitleAndIsNotWarnedTwice(): void
    {
        $company = $this->people(1);
        $responsible = $this->people(20);
        $subscriber = $this->subscriber(responders: [$responsible], admins: [$this->people(7)]);
        $task = $this->task(901, 'support', $company, $this->people(50), $this->people(50), $responsible);

        $subscriber->onEntityChanged(new EntityChangedEvent($task, EntityChangedEvent::POST_PERSIST));

        self::assertSame(['Novo chamado para você', 'Novo chamado'], array_map(static fn($m) => $m->title, $this->sent));
        self::assertSame([[20], [7]], array_map(static fn($m) => $m->peopleIds, $this->sent));
    }

    public function testChatEscalatedByTheAiIsANewRequest(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [], admins: [$this->people(7)]);
        $old = $this->task(902, 'ia', $company, $client, $client);
        $task = $this->task(902, 'support', $company, $client, $client);

        $subscriber->onEntityChanged(new EntityChangedEvent($task, EntityChangedEvent::POST_UPDATE, $old));

        self::assertCount(1, $this->sent);
        self::assertSame('Novo chamado', $this->sent[0]->title);
        self::assertSame([7], $this->sent[0]->peopleIds);
    }

    public function testFirstMessageDoesNotRepeatTheWarningButLaterRequestsDo(): void
    {
        $company = $this->people(1);
        $author = $this->people(50);
        $responder = $this->people(20);
        $subscriber = $this->subscriber(responders: [$responder], admins: [], customerSide: true);
        $task = $this->task(903, 'support', $company, $author, $author);
        $subscriber->onEntityChanged(new EntityChangedEvent($task, EntityChangedEvent::POST_PERSIST));

        $message = $this->createStub(TaskInteration::class);
        $message->method('getTask')->willReturn($task);
        $message->method('getType')->willReturn('comment');
        $message->method('getRegisteredBy')->willReturn($author);
        $message->method('getVisibility')->willReturn('public');
        $message->method('getBody')->willReturn('Oi');
        $subscriber->onEntityChanged(new EntityChangedEvent($message, EntityChangedEvent::POST_PERSIST));

        self::assertCount(1, $this->sent, 'the responder already got "Novo chamado"');

        $other = $this->task(904, 'support', $company, $author, $author);
        $otherMessage = $this->createStub(TaskInteration::class);
        $otherMessage->method('getTask')->willReturn($other);
        $otherMessage->method('getType')->willReturn('comment');
        $otherMessage->method('getRegisteredBy')->willReturn($author);
        $otherMessage->method('getVisibility')->willReturn('public');
        $otherMessage->method('getBody')->willReturn('Oi');
        $subscriber->onEntityChanged(new EntityChangedEvent($otherMessage, EntityChangedEvent::POST_PERSIST));

        self::assertCount(2, $this->sent);
        self::assertSame([20], $this->sent[1]->peopleIds);
    }

    public function testNewContactAndItsCustomerMessagesReachSupportAndAdmins(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(905, 'ia', $company, $client, $client);

        $subscriber->onEntityChanged(new EntityChangedEvent($task, EntityChangedEvent::POST_PERSIST));
        self::assertSame('Novo contato', $this->sent[0]->title);
        self::assertSame([20, 7], $this->sent[0]->peopleIds);

        // The first message does not repeat the warning; a later one (after the window) or another contact does.
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));
        self::assertCount(1, $this->sent);

        $other = $this->task(906, 'triage', $company, $client, $client);
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($other, $client, 'Quero um orçamento'), EntityChangedEvent::POST_PERSIST));
        self::assertCount(2, $this->sent);
        self::assertSame([20, 7], $this->sent[1]->peopleIds);
        self::assertSame('Quero um orçamento', $this->sent[1]->body);
    }

    public function testContactRepliesFromTheCompanyAndTheInternalAiChatDoNotPush(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(907, 'ia', $company, $client, $client);
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $this->people(7), 'Resposta'), EntityChangedEvent::POST_PERSIST));

        $internal = $this->task(908, 'ia', $company, $this->people(7), $this->people(7), null, ['channel' => 'mcp']);
        $subscriber->onEntityChanged(new EntityChangedEvent($internal, EntityChangedEvent::POST_PERSIST));
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($internal, $this->people(7), 'Oi IA'), EntityChangedEvent::POST_PERSIST));

        self::assertSame([], $this->sent);
    }

    public function testContactWithAResponsibleWarnsOnlyThem(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(909, 'ia', $company, $client, $client, $this->people(26));
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));

        self::assertSame([[26]], array_map(static fn($m) => $m->peopleIds, $this->sent));
    }

    /** What is not stuck with the attendant does not reach them (api-platform-integration#684). */
    public function testAttendantIsNotWarnedWhileTheAiAttendsButTheCustomerGetsTheAnswer(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $attendant = $this->people(26);
        $ai = $this->people(90);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(910, 'support', $company, $client, $client, $attendant, aiAgent: 'auto');

        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));
        self::assertSame([], $this->sent, 'the AI answers this customer message');

        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $ai, 'Resposta da IA'), EntityChangedEvent::POST_PERSIST));
        self::assertSame([[50]], array_map(static fn($m) => $m->peopleIds, $this->sent));
    }

    public function testCustomerMessageReachesTheAttendantWhenNoAiAttends(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);

        $task = $this->task(911, 'support', $company, $client, $client, $this->people(26));
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));
        $task = $this->task(912, 'support', $company, $client, $client);
        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));

        self::assertSame([[26], [20]], array_map(static fn($m) => $m->peopleIds, $this->sent), 'without a responsible, the responders');
    }

    public function testColleaguesAndPrivateNotesDoNotWarnTheAttendant(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [], admins: []);
        $task = $this->task(913, 'support', $company, $client, $client, $this->people(26));

        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $this->people(27), 'Nota', 'private'), EntityChangedEvent::POST_PERSIST));
        self::assertSame([], $this->sent);

        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $this->people(27), 'Resposta'), EntityChangedEvent::POST_PERSIST));
        self::assertSame([[50]], array_map(static fn($m) => $m->peopleIds, $this->sent), 'only the customer');
    }

    /** The customer hears of every public answer, whoever wrote it, and never of an internal message. */
    public function testCustomerGetsPublicAnswersOfAnyoneAndNeverInternalMessages(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $responsible = $this->people(26);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(919, 'support', $company, $client, $client, $responsible);

        foreach ([$responsible, $this->people(27), $company] as $author) {
            foreach (['done', 'error'] as $status) {
                $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $author, 'Interna', 'private', $status), EntityChangedEvent::POST_PERSIST));
            }
        }
        foreach ($this->sent as $push) {
            self::assertNotContains(50, $push->peopleIds);
            self::assertStringNotContainsString('Interna', $push->body);
        }

        $this->sent = [];
        foreach ([$responsible, $this->people(27)] as $author) {
            $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $author, 'Resposta'), EntityChangedEvent::POST_PERSIST));
        }
        self::assertSame([[50], [50]], array_map(static fn($m) => $m->peopleIds, $this->sent));
    }

    public function testAiThatGaveUpWarnsTheAttendant(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $failure = fn(Task $task) => $this->message($task, $company, '[Interno] Falha na resposta automática: x', 'private', 'error');

        foreach ([
            $this->task(914, 'support', $company, $client, $client, $this->people(26), aiAgent: 'auto'),
            $this->task(915, 'support', $company, $client, $client, aiAgent: 'auto'),
            $this->task(916, 'ia', $company, $client, $client, aiAgent: 'auto'),
        ] as $task) {
            $subscriber->onEntityChanged(new EntityChangedEvent($failure($task), EntityChangedEvent::POST_PERSIST));
        }

        self::assertSame([[26], [20], [20, 7]], array_map(static fn($m) => $m->peopleIds, $this->sent));
        self::assertSame('A IA não respondeu o cliente', $this->sent[0]->title);
        self::assertStringNotContainsString('Falha', $this->sent[0]->body);
    }

    public function testAiHandingTheRequestBackWarnsWhoWasAlreadyResponsible(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $attendant = $this->people(26);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $old = $this->task(917, 'support', $company, $client, $client, $attendant, aiAgent: 'auto');
        $new = $this->task(917, 'support', $company, $client, $client, $attendant);

        $subscriber->onEntityChanged(new EntityChangedEvent($new, EntityChangedEvent::POST_UPDATE, $old));
        self::assertSame([[26]], array_map(static fn($m) => $m->peopleIds, $this->sent));
        self::assertSame('Chamado aguardando você', $this->sent[0]->title);

        // Giving it back to the AI, or closing it, is not a warning.
        $subscriber->onEntityChanged(new EntityChangedEvent($old, EntityChangedEvent::POST_UPDATE, $new));
        $closed = $this->task(917, 'support', $company, $client, $client, $attendant, realStatus: 'closed');
        $subscriber->onEntityChanged(new EntityChangedEvent($closed, EntityChangedEvent::POST_UPDATE, $old));
        self::assertCount(1, $this->sent);
    }

    public function testContactAttendedByTheAiDoesNotPushItsMessages(): void
    {
        $company = $this->people(1);
        $client = $this->people(50);
        $subscriber = $this->subscriber(responders: [$this->people(20)], admins: [$this->people(7)]);
        $task = $this->task(918, 'ia', $company, $client, $client, aiAgent: 'auto');

        $subscriber->onEntityChanged(new EntityChangedEvent($this->message($task, $client, 'Oi'), EntityChangedEvent::POST_PERSIST));

        self::assertSame([], $this->sent);
    }

    private function message(Task $task, People $author, string $body, string $visibility = 'public', string $status = 'done'): TaskInteration
    {
        $message = $this->createStub(TaskInteration::class);
        $message->method('getStatus')->willReturn($status);
        $message->method('getTask')->willReturn($task);
        $message->method('getType')->willReturn('comment');
        $message->method('getRegisteredBy')->willReturn($author);
        $message->method('getVisibility')->willReturn($visibility);
        $message->method('getBody')->willReturn($body);

        return $message;
    }

    private function subscriber(array $responders, array $admins, bool $customerSide = false): TicketPushSubscriber
    {
        $this->sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) {
            $this->sent[] = $message;

            return new Envelope($message);
        });
        $rules = $this->createStub(TicketRulesService::class);
        $rules->method('responders')->willReturn($responders);
        $rules->method('isCustomerSide')->willReturnCallback(static fn(Task $task, People $people) => $customerSide || $people->getId() === $task->getClient()?->getId());

        $links = array_map(function (People $people) {
            $link = $this->createStub(PeopleLink::class);
            $link->method('getPeople')->willReturn($people);
            $link->method('getEnabled')->willReturn(true);

            return $link;
        }, $admins);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($links);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        return new TicketPushSubscriber($bus, $rules, $this->createStub(TokenStorageInterface::class), $manager);
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }

    private function task(int $id, string $type, People $provider, People $registeredBy, ?People $client, ?People $taskFor = null, array $announce = [], ?string $aiAgent = null, string $realStatus = 'open'): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn($id);
        $task->method('getType')->willReturn($type);
        $task->method('getProvider')->willReturn($provider);
        $task->method('getRegisteredBy')->willReturn($registeredBy);
        $task->method('getClient')->willReturn($client);
        $task->method('getTaskFor')->willReturn($taskFor);
        $task->method('getAiAgent')->willReturn($aiAgent);
        $status = $this->createStub(Status::class);
        $status->method('getRealStatus')->willReturn($realStatus);
        $task->method('getTaskStatus')->willReturn($status);
        $task->method('getName')->willReturn('Empresa: ajuda');
        $task->method('getAnnounce')->willReturnCallback(static fn(bool $decode = false) => $decode ? $announce : (string) json_encode($announce));

        return $task;
    }
}
