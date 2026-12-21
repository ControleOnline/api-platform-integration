<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Message;

use ControleOnline\Message\SendTicketPushMessage;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#375: messages queued before "type" existed still work. */
final class SendTicketPushMessageTest extends TestCase
{
    public function testTypeDefaultsToTicketAndSurvivesOldQueuedPayloads(): void
    {
        self::assertSame('ticket', (new SendTicketPushMessage([7], 'T', 'B', 1))->type);
        self::assertSame('ticketEscalation', (new SendTicketPushMessage([7], 'T', 'B', 1, 'ticketEscalation'))->type);

        // Serialized shape of the message before this change (no "type" property).
        $old = 'O:44:"ControleOnline\\Message\\SendTicketPushMessage":4:{s:9:"peopleIds";a:1:{i:0;i:7;}s:5:"title";s:1:"T";s:4:"body";s:1:"B";s:6:"taskId";i:64;}';
        $message = unserialize($old);

        self::assertInstanceOf(SendTicketPushMessage::class, $message);
        self::assertSame('ticket', $message->type);
        self::assertSame(64, $message->taskId);
        self::assertSame('', $message->taskType);
    }

    /** api-platform-integration#420: the task type rides along, '' on messages queued before it. */
    public function testTaskTypeDefaultsToEmpty(): void
    {
        self::assertSame('', (new SendTicketPushMessage([7], 'T', 'B', 1))->taskType);
        self::assertSame('relationship', (new SendTicketPushMessage([7], 'T', 'B', 1, 'ticket', 'relationship'))->taskType);

        // Serialized before taskType existed (with type).
        $old = serialize(new SendTicketPushMessage([7], 'T', 'B', 64, 'ticketEscalation'));
        $old = str_replace(['O:44:"ControleOnline\\Message\\SendTicketPushMessage":6:', 's:8:"taskType";s:0:"";'], ['O:44:"ControleOnline\\Message\\SendTicketPushMessage":5:', ''], $old);
        self::assertStringNotContainsString('taskType', $old);
        $message = unserialize($old);
        self::assertInstanceOf(SendTicketPushMessage::class, $message);
        self::assertSame('ticketEscalation', $message->type);
        self::assertSame('', $message->taskType);
    }
}
