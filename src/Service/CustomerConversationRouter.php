<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\Connection;
use ControleOnline\Entity\People;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Messages\MessageInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Single entry for customer messages from any connection (WhatsApp official, WhatsApp QR, e-mail).
 *
 * - Company with an AI configured: the message joins/opens the conversation with the AI assigned;
 *   the AI answers, classifies, and hands off to relationship (CRM) or support when needed.
 * - No AI: the request opens in the company's attendance context (conversation-contexts; with more
 *   than one, the customer picks it in a simple menu, app-community#1764); humans answer.
 *   QR WhatsApp keeps its message automations (n8n) on the opened request.
 * Employees follow everything in CRM / Support (and prompt the AI in /ai).
 */
class CustomerConversationRouter
{
    public const AI_CONFIG_KEY = 'ai-providers';

    public function __construct(
        private EntityManagerInterface $manager,
        private TaskInterationService $taskInterationService,
        private IntegrationService $integrationService,
        private ConversationRealtimeNotifier $realtime,
        private ?AutomationMessagesService $automationMessages = null,
        private ?WhatsAppTypingService $typing = null,
        private ?TicketAiResumeService $aiResume = null,
    ) {
    }

    /**
     * @param bool $deferAi voice notes being transcribed: the AI answers when the text arrives
     *                      (transcribed()), not to an empty "[audio]" (app-community#1768)
     */
    /** @param array{thread?: list<string>, participants?: list<string>} $email e-mail thread and participants (#1799) */
    public function receive(MessageInterface $message, Connection $connection, string $name = '', bool $deferAi = false, array $email = []): ?TaskInteration
    {
        $company = $connection->getPeople();
        $isEmail = method_exists($connection, 'isEmail') && $connection->isEmail();
        $isOfficial = method_exists($connection, 'isOfficialWhatsApp') && $connection->isOfficialWhatsApp();
        // Official WhatsApp and e-mail (app-community#1643): the request opens in the connection
        // context (relationship -> CRM distribution, support -> support rule); the AI only answers
        // when someone triggers it on the request ("Acionar IA" sets tasks.ai_agent).
        $aiAvailable = ($isOfficial || $isEmail) ? false : $this->companyHasAi($company);

        $interaction = $this->taskInterationService->receiveCustomerMessage($message, $connection, $name, $aiAvailable, $email);
        $task = $interaction->getTask();

        // QR WhatsApp companies without AI keep their message automations on the request
        // (not while the customer is still choosing the context in the menu).
        if (!$isOfficial && !$aiAvailable && !$isEmail && $this->automationMessages
            && $task->getType() !== ConversationContextService::TRIAGE_TYPE) {
            $this->automationMessages->receiveMessage($message, $connection, $task);
        }
        $this->realtime->notify($company, $task, [
            'event' => 'conversation_message',
            'channel' => $isEmail ? 'email' : 'whatsapp',
            'status' => 'received',
            'interaction_id' => $interaction->getId(),
        ]);

        // The AI is answering: the customer sees his message read and "digitando..." (app-community#1783).
        if ($isOfficial && $this->typing && method_exists($task, 'getAiAgent') && $task->getAiAgent()
            && method_exists($message, 'getMessageId')) {
            $this->typing->readAndTyping($connection, (string) $message->getMessageId());
        }

        if (!$deferAi) {
            // Human-pending request: N unanswered messages (or the waiting time) give it
            // back to the AI before queueing the answer (api-platform-mcp#214).
            $this->aiResume?->onCustomerMessage($interaction, $company);
            $this->askAi($interaction, $company);
        }

        return $interaction;
    }

    /** Queues the AI answer to a customer message while an AI is assigned to the request. */
    public function askAi(TaskInteration $interaction, People $company): void
    {
        $task = $interaction->getTask();
        if (!method_exists($task, 'getAiAgent') || !$task->getAiAgent()) {
            return;
        }
        $this->integrationService->addIntegration((string) json_encode([
            'action' => 'mcp_chat',
            'channel' => 'customer',
            'trigger' => 'customer',
            'task_id' => $task->getId(),
            'interaction_id' => $interaction->getId(),
            'company_id' => $company->getId(),
            'provider' => $task->getAiAgent() !== 'auto' ? $task->getAiAgent() : null,
        ], JSON_UNESCAPED_UNICODE), 'McpChat', null, null, $company);
    }

    /**
     * The text of a voice note arrived (or the transcription failed): the screens refresh the message
     * and, when it came from the customer, the AI answers it now.
     */
    public function transcribed(TaskInteration $interaction): void
    {
        $task = $interaction->getTask();
        $company = $task?->getProvider();
        if (!$company instanceof People) {
            return;
        }
        $this->realtime->notify($company, $task, [
            'event' => 'conversation_message',
            'status' => 'updated',
            'interaction_id' => $interaction->getId(),
        ]);
        $client = $task->getClient();
        if ($interaction->getVisibility() === 'public' && $client instanceof People
            && (int) $interaction->getRegisteredBy()?->getId() === (int) $client->getId()) {
            $this->aiResume?->onCustomerMessage($interaction, $company);
            $this->askAi($interaction, $company);
        }
    }

    /** An enabled provider with an API key in the company's ai-providers config. */
    public function companyHasAi(People $company): bool
    {
        $row = $this->manager->getRepository(Config::class)->findOneBy([
            'people' => $company,
            'configKey' => self::AI_CONFIG_KEY,
        ]);
        $providers = $row ? json_decode((string) $row->getConfigValue(), true) : null;
        foreach (is_array($providers) ? $providers : [] as $cfg) {
            if (is_array($cfg) && !empty($cfg['enabled']) && !empty($cfg['api_key'])) {
                return true;
            }
        }

        return false;
    }
}
