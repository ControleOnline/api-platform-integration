<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Email\MimeMessageParser;
use ControleOnline\Service\EmailOutboundService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/** E-mail conversations grouped by thread, with every participant (app-community#1799). */
class EmailThreadParticipantsTest extends TestCase
{
    public function testParserReadsTheThreadAndEveryoneTheEmailWasSentTo(): void
    {
        $raw = "From: Ana <ana@cliente.com>\r\n"
            . "To: Suporte <suporte@empresa.com>, \"Bia, Financeiro\" <BIA@cliente.com>\r\n"
            . "Cc: carlos@cliente.com\r\n"
            . "Subject: Re: Nota fiscal\r\n"
            . "Message-ID: <m3@cliente.com>\r\n"
            . "In-Reply-To: <m2@empresa.com>\r\n"
            . "References: <m1@cliente.com>\r\n <m2@empresa.com>\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\nSegue o comprovante.\r\n";

        $parsed = MimeMessageParser::parse($raw);

        self::assertSame(['<m1@cliente.com>', '<m2@empresa.com>'], $parsed['references']);
        self::assertSame(['suporte@empresa.com', 'bia@cliente.com', 'carlos@cliente.com'], $parsed['participants']);
    }

    public function testCcKeepsOnlyValidOtherAddresses(): void
    {
        self::assertSame(['bia@cliente.com'], EmailOutboundService::validCc(['BIA@cliente.com', 'suporte@empresa.com', 'ana@cliente.com', 'x', 'bia@cliente.com'], ['suporte@empresa.com', 'ana@cliente.com']));
    }

    public function testAnswerGoesInTheSameThread(): void
    {
        $email = new Email();
        EmailOutboundService::thread($email, [
            'message_id' => '<task-7.10.ab12@empresa.com>',
            'in_reply_to' => '<m3@cliente.com>',
            'references' => ['<m1@cliente.com>', '<m2@empresa.com>', '<m3@cliente.com>', 'lixo'],
        ]);
        $headers = $email->getHeaders();

        self::assertSame('<task-7.10.ab12@empresa.com>', $headers->get('Message-ID')->getBodyAsString());
        self::assertSame('<m3@cliente.com>', $headers->get('In-Reply-To')->getBodyAsString());
        self::assertSame('<m1@cliente.com> <m2@empresa.com> <m3@cliente.com>', $headers->get('References')->getBodyAsString());
    }

    public function testNoThreadHeadersWithoutIds(): void
    {
        $email = new Email();
        EmailOutboundService::thread($email, []);

        self::assertFalse($email->getHeaders()->has('In-Reply-To'));
        self::assertFalse($email->getHeaders()->has('References'));
    }
}
