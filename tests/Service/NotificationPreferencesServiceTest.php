<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\NotificationPreferencesService;
use PHPUnit\Framework\TestCase;

/** Personal notification preferences (ui-common#243): everything on by default. */
final class NotificationPreferencesServiceTest extends TestCase
{
    public function testDefaultsAreEverythingOnWithFirstRegisteredContacts(): void
    {
        $preferences = NotificationPreferencesService::defaults(
            ['Luiz@Example.com', 'outro@example.com'],
            ['5511999999999', '5511888888888']
        );

        foreach (['order', 'ticket', 'ticketEscalation'] as $type) {
            self::assertTrue($preferences[$type]['enabled'], $type);
            self::assertSame(['push' => true, 'email' => true, 'whatsapp' => true], $preferences[$type]['channels'], $type);
            self::assertSame('luiz@example.com', $preferences[$type]['email'], $type);
            self::assertSame('5511999999999', $preferences[$type]['whatsapp'], $type);
        }
    }

    public function testNormalizeKeepsTurnedOffTypeAndChannelAndChosenContacts(): void
    {
        $preferences = NotificationPreferencesService::normalize([
            'ticket' => [
                'enabled' => false,
                'channels' => ['push' => true, 'email' => false, 'whatsapp' => '0'],
                'email' => 'outro@example.com',
                'whatsapp' => '11 98888-8888',
            ],
            'unknownType' => ['enabled' => false],
        ], ['luiz@example.com', 'outro@example.com'], ['5511999999999', '5511988888888']);

        self::assertFalse($preferences['ticket']['enabled']);
        self::assertSame(['push' => true, 'email' => false, 'whatsapp' => false], $preferences['ticket']['channels']);
        self::assertSame('outro@example.com', $preferences['ticket']['email']);
        // Without the 55 country code it is still the registered number.
        self::assertSame('11988888888', $preferences['ticket']['whatsapp']);
        self::assertArrayNotHasKey('unknownType', $preferences);
        self::assertTrue($preferences['order']['enabled']);
    }

    public function testNormalizeFallsBackWhenChosenContactIsNotRegistered(): void
    {
        $preferences = NotificationPreferencesService::normalize([
            'order' => ['email' => 'estranho@example.com', 'whatsapp' => '5511000000000'],
        ], ['luiz@example.com'], ['5511999999999']);

        self::assertSame('luiz@example.com', $preferences['order']['email']);
        self::assertSame('5511999999999', $preferences['order']['whatsapp']);
    }

    public function testValidationRefusesUnknownTypeChannelAndUnregisteredContacts(): void
    {
        $emails = ['luiz@example.com'];
        $phones = ['5511999999999'];

        self::assertSame('', NotificationPreferencesService::validationError(
            ['order' => ['enabled' => true, 'channels' => ['push' => true], 'email' => 'luiz@example.com', 'whatsapp' => '11999999999']],
            $emails,
            $phones
        ));
        self::assertStringContainsString('desconhecido', NotificationPreferencesService::validationError(['sms' => []], $emails, $phones));
        self::assertStringContainsString('desconhecido', NotificationPreferencesService::validationError(
            ['order' => ['channels' => ['sms' => true]]],
            $emails,
            $phones
        ));
        self::assertStringContainsString('e-mail cadastrado', NotificationPreferencesService::validationError(
            ['order' => ['email' => 'estranho@example.com']],
            $emails,
            $phones
        ));
        self::assertStringContainsString('número cadastrado', NotificationPreferencesService::validationError(
            ['order' => ['whatsapp' => '5511000000000']],
            $emails,
            $phones
        ));
    }

    public function testChannelEnabledAndTestContent(): void
    {
        $preferences = NotificationPreferencesService::normalize([
            'ticketEscalation' => ['channels' => ['whatsapp' => false]],
        ]);

        self::assertTrue(NotificationPreferencesService::isChannelEnabled($preferences, 'ticketEscalation', 'push'));
        self::assertFalse(NotificationPreferencesService::isChannelEnabled($preferences, 'ticketEscalation', 'whatsapp'));
        self::assertSame('[TESTE] Chamados', NotificationPreferencesService::testContent('ticket')['title']);
        self::assertSame('5511999999999', NotificationPreferencesService::whatsappDestination('11 99999-9999'));
        self::assertSame('5511999999999', NotificationPreferencesService::whatsappDestination('5511999999999'));
    }
}
