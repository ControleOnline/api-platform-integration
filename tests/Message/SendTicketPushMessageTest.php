<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Message;

use ControleOnline\Message\SendTicketPushMessage;
use ControleOnline\MessageHandler\TicketPushMessageHandler;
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
        $old = 'O:44:"ControleOnline\\Message\\SendTicketPushMessage":5:{s:4:"type";s:16:"ticketEscalation";s:9:"peopleIds";a:1:{i:0;i:7;}s:5:"title";s:1:"T";s:4:"body";s:1:"B";s:6:"taskId";i:64;}';
        $message = unserialize($old);
        self::assertInstanceOf(SendTicketPushMessage::class, $message);
        self::assertSame('ticketEscalation', $message->type);
        self::assertSame('', $message->taskType);
    }

    /** app-community#2182: every new warning gets its own id, kept across serialize (retries). */
    public function testEachMessageGetsAPushIdThatSurvivesTheQueue(): void
    {
        $first = new SendTicketPushMessage([7], 'T', 'B', 1);
        $second = new SendTicketPushMessage([7], 'T', 'B', 1);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->pushId);
        self::assertNotSame($first->pushId, $second->pushId);
        self::assertSame($first->pushId, unserialize(serialize($first))->pushId);
        self::assertSame('given', (new SendTicketPushMessage([7], 'T', 'B', 1, 'ticket', '', 'given'))->pushId);

        // Queued before pushId existed: unserialize keeps the default ''.
        $old = 'O:44:"ControleOnline\\Message\\SendTicketPushMessage":6:{s:4:"type";s:6:"ticket";s:8:"taskType";s:7:"support";s:9:"peopleIds";a:1:{i:0;i:7;}s:5:"title";s:1:"T";s:4:"body";s:1:"B";s:6:"taskId";i:134;}';
        $legacy = unserialize($old);
        self::assertInstanceOf(SendTicketPushMessage::class, $legacy);
        self::assertSame('', $legacy->pushId);
    }

    /** The handler keeps one delivery key per message; old messages get a stable one from their content. */
    public function testHandlerDeliveryKey(): void
    {
        $message = new SendTicketPushMessage([7], 'T', 'B', 1);
        self::assertSame($message->pushId, TicketPushMessageHandler::deliveryKey($message));

        $legacy = unserialize('O:44:"ControleOnline\\Message\\SendTicketPushMessage":4:{s:9:"peopleIds";a:2:{i:0;i:9;i:1;i:7;}s:5:"title";s:1:"T";s:4:"body";s:1:"B";s:6:"taskId";i:134;}');
        $same = unserialize('O:44:"ControleOnline\\Message\\SendTicketPushMessage":4:{s:9:"peopleIds";a:2:{i:0;i:7;i:1;i:9;}s:5:"title";s:1:"T";s:4:"body";s:1:"B";s:6:"taskId";i:134;}');
        $key = TicketPushMessageHandler::deliveryKey($legacy);
        self::assertStringStartsWith('legacy-', $key);
        self::assertSame($key, TicketPushMessageHandler::deliveryKey($same));
        $same->body = 'Outro';
        self::assertNotSame($key, TicketPushMessageHandler::deliveryKey($same));
    }
}
