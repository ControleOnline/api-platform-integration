<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\Connection;
use ControleOnline\Service\WhatsAppTypingService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Read + typing indicator on the official WhatsApp (app-community#1783). */
final class WhatsAppTypingServiceTest extends TestCase
{
    public function testMarksReadWithTypingOnTheOfficialConnection(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isOfficialWhatsApp')->willReturn(true);
        $connection->method('getChannelConfigArray')->willReturn(['access_token' => 't', 'phone_number_id' => '123']);

        $sent = null;
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('request')->willReturnCallback(function ($method, $url, $options) use (&$sent) {
            $sent = [$method, $url, $options['json']];

            return new Response(200, [], '{"success":true}');
        });

        self::assertTrue((new WhatsAppTypingService($http))->readAndTyping($connection, 'wamid.ABC'));
        self::assertSame('POST', $sent[0]);
        self::assertSame('https://graph.facebook.com/v22.0/123/messages', $sent[1]);
        self::assertSame(['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => 'wamid.ABC', 'typing_indicator' => ['type' => 'text']], $sent[2]);
    }

    public function testSkipsWithoutMessageIdOrOnTheQrConnection(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('request');
        $official = $this->createStub(Connection::class);
        $official->method('isOfficialWhatsApp')->willReturn(true);
        $qr = $this->createStub(Connection::class);
        $qr->method('isOfficialWhatsApp')->willReturn(false);

        $service = new WhatsAppTypingService($http);
        self::assertFalse($service->readAndTyping($official, ''));
        self::assertFalse($service->readAndTyping($qr, 'wamid.ABC'));
    }
}
