<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Event\EntityChangedEvent;
use ControleOnline\Listener\TicketRealtimeSubscriber;
use ControleOnline\Service\ConversationRealtimeNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** An internal message is never announced to the customer side (api-platform-integration#684). */
final class TicketRealtimeSubscriberTest extends TestCase
{
    /** @var list<array{int, ?int}> company id, interaction id */
    private array $sent = [];

    public function testInternalMessageIsAnnouncedOnlyToTheProvider(): void
    {
        $subscriber = $this->subscriber();
        $subscriber->onEntityChanged($this->message(10, 'private'));
        $subscriber->flush();

        self::assertSame([[1, 10]], $this->sent);
    }

    public function testPublicMessageIsAnnouncedToBothSides(): void
    {
        $subscriber = $this->subscriber();
        $subscriber->onEntityChanged($this->message(11, 'public'));
        $subscriber->flush();

        self::assertSame([[1, 11], [50, 11]], $this->sent);
    }

    public function testInternalNoteSavedWithAPublicAnswerOrAStatusChangeKeepsItsIdFromTheCustomer(): void
    {
        $subscriber = $this->subscriber();
        $subscriber->onEntityChanged($this->message(12, 'public'));
        $subscriber->onEntityChanged($this->message(13, 'private'));
        $subscriber->flush();
        self::assertSame([[1, 13], [50, 12]], $this->sent);

        $this->sent = [];
        $subscriber->onEntityChanged(new EntityChangedEvent($this->task(), 'postUpdate'));
        $subscriber->onEntityChanged($this->message(14, 'private'));
        $subscriber->flush();
        self::assertSame([[1, 14], [50, null]], $this->sent);
    }

    private function subscriber(): TicketRealtimeSubscriber
    {
        $notifier = $this->createStub(ConversationRealtimeNotifier::class);
        $notifier->method('notify')->willReturnCallback(function (People $company, Task $task, array $event): int {
            $this->sent[] = [$company->getId(), $event['interaction_id']];

            return 1;
        });
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        return new TicketRealtimeSubscriber($notifier, $manager);
    }

    private function message(int $id, string $visibility): EntityChangedEvent
    {
        $message = $this->createStub(TaskInteration::class);
        $message->method('getId')->willReturn($id);
        $message->method('getVisibility')->willReturn($visibility);
        $message->method('getTask')->willReturn($this->task());

        return new EntityChangedEvent($message, 'postPersist');
    }

    private function task(): Task
    {
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn(900);
        $task->method('getType')->willReturn('support');
        $task->method('getProvider')->willReturn($this->people(1));
        $task->method('getClient')->willReturn($this->people(50));

        return $task;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }
}
