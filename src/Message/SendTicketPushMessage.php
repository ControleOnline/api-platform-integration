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

    /**
     * Unique id of this warning (app-community#2182): a Messenger retry or a redelivery of the same
     * message (a worker that died before the ack is redelivered after an hour) must not show the
     * warning again. '' for messages queued before this field existed (the handler derives one).
     */
    public string $pushId = '';

    /** @param list<int> $peopleIds */
    public function __construct(
        public array $peopleIds,
        public string $title,
        public string $body,
        public int $taskId,
        string $type = 'ticket',
        string $taskType = '',
        string $pushId = '',
    ) {
        $this->type = $type;
        $this->taskType = $taskType;
        $this->pushId = $pushId !== '' ? $pushId : bin2hex(random_bytes(16));
    }
}
