<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\ConversationRealtimeNotifier;
use ControleOnline\Service\CustomerConversationRouter;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\TaskInterationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Voice notes: the AI answers once the transcription arrives, only for the customer's own message (app-community#1768). */
final class CustomerConversationRouterTranscribedTest extends TestCase
{
    public function testCustomerVoiceNoteAsksTheAiWhenTheTextArrives(): void
    {
        $integration = $this->createMock(IntegrationService::class);
        $integration->expects(self::once())->method('addIntegration')
            ->with(self::callback(static fn (string $body): bool => json_decode($body, true)['interaction_id'] === 371
                && json_decode($body, true)['action'] === 'mcp_chat'), 'McpChat');

        $this->router($integration)->transcribed($this->interaction(7, 'auto'));
    }

    public function testEmployeeVoiceNoteDoesNotAskTheAi(): void
    {
        $integration = $this->createMock(IntegrationService::class);
        $integration->expects(self::never())->method('addIntegration');

        $this->router($integration)->transcribed($this->interaction(55, 'auto'));
    }

    public function testNoAiAssignedNoAnswer(): void
    {
        $integration = $this->createMock(IntegrationService::class);
        $integration->expects(self::never())->method('addIntegration');

        $this->router($integration)->transcribed($this->interaction(7, null));
    }

    private function router(IntegrationService $integration): CustomerConversationRouter
    {
        return new CustomerConversationRouter(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(TaskInterationService::class),
            $integration,
            $this->createStub(ConversationRealtimeNotifier::class),
        );
    }

    private function interaction(int $authorId, ?string $aiAgent): TaskInteration
    {
        $company = $this->people(1);
        $task = $this->createStub(Task::class);
        $task->method('getId')->willReturn(64);
        $task->method('getProvider')->willReturn($company);
        $task->method('getClient')->willReturn($this->people(7));
        $task->method('getAiAgent')->willReturn($aiAgent);

        $interaction = $this->createStub(TaskInteration::class);
        $interaction->method('getId')->willReturn(371);
        $interaction->method('getTask')->willReturn($task);
        $interaction->method('getVisibility')->willReturn('public');
        $interaction->method('getRegisteredBy')->willReturn($this->people($authorId));

        return $interaction;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }
}
