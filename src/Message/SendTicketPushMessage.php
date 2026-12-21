<?php

namespace ControleOnline\Message;

/** Push to the people involved in a request (relationship/support); handled async. */
class SendTicketPushMessage
{
    /**
     * Notification type checked against the recipients' preferences
     * (api-platform-integration#375). A plain property with a default, so
     * messages queued before this field existed still unserialize as "ticket".
     */
    public string $type = 'ticket';

    /**
     * Task type of the request (relationship, support...): picks the app that
     * gets the push on a phone with more than one (api-platform-integration#420).
     * '' for messages queued before this field existed.
     */
    public string $taskType = '';

    /** @param list<int> $peopleIds */
    public function __construct(
        public array $peopleIds,
        public string $title,
        public string $body,
        public int $taskId,
        string $type = 'ticket',
        string $taskType = '',
    ) {
        $this->type = $type;
        $this->taskType = $taskType;
    }
}
