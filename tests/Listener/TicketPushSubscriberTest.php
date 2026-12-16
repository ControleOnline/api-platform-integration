<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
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

    private function task(int $id, string $type, People $provider, People $registeredBy, ?People $client, ?People $taskFor = null): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn($id);
        $task->method('getType')->willReturn($type);
        $task->method('getProvider')->willReturn($provider);
        $task->method('getRegisteredBy')->willReturn($registeredBy);
        $task->method('getClient')->willReturn($client);
        $task->method('getTaskFor')->willReturn($taskFor);
        $task->method('getName')->willReturn('Empresa: ajuda');

        return $task;
    }
}
