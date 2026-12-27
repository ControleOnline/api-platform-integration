<?php

namespace ControleOnline\MessageHandler;

use ControleOnline\Message\SendTicketPushMessage;
use ControleOnline\Service\TicketPushService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class TicketPushMessageHandler
{
    public function __construct(private TicketPushService $ticketPushService) {}

    public function __invoke(SendTicketPushMessage $message): void
    {
        $this->ticketPushService->send(
            $message->peopleIds,
            $message->title,
            $message->body,
            $message->taskId,
            $message->type ?: 'ticket',
            $message->taskType,
            self::deliveryKey($message),
        );
    }

    /**
     * Same key on every retry/redelivery of one message (app-community#2182). Messages queued before
     * pushId existed get one from their content and tenant, so a message stuck in the hourly
     * redelivery loop is shown once more at most.
     */
    public static function deliveryKey(SendTicketPushMessage $message): string
    {
        if ($message->pushId !== '') {
            return $message->pushId;
        }
        $people = array_values(array_unique(array_map('intval', $message->peopleIds)));
        sort($people);
        $domain = (string) ($_SERVER['APP_DOMAIN'] ?? $_ENV['APP_DOMAIN'] ?? getenv('APP_DOMAIN') ?: '');

        return 'legacy-' . hash('sha256', json_encode([$domain, $message->taskId, $message->type, $message->title, $message->body, $people]));
    }
}
