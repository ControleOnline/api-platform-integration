<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\WebhookBaseUrl;
use PHPUnit\Framework\TestCase;

class WebhookBaseUrlTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_BASE_URL']);
    }

    public function testProductionUsesTheWebhookHost(): void
    {
        self::assertSame('https://webhook.controleonline.com', WebhookBaseUrl::resolve('https://api.controleonline.com'));
    }

    public function testOtherEnvironmentsKeepTheirOwnHost(): void
    {
        self::assertSame('https://dd.controleonline.com', WebhookBaseUrl::resolve('https://dd.controleonline.com/'));
    }

    public function testConfiguredBaseWins(): void
    {
        $_ENV['WEBHOOK_BASE_URL'] = 'https://hooks.example.test/';

        self::assertSame('https://hooks.example.test', WebhookBaseUrl::resolve('https://api.controleonline.com'));
    }

    public function testShortPathsOnlyOnTheWebhookHost(): void
    {
        self::assertSame('https://webhook.controleonline.com/transcription', WebhookBaseUrl::url('https://api.controleonline.com', '/transcription'));
        self::assertSame('https://webhook.controleonline.com/mercadolivre', WebhookBaseUrl::url('https://api.controleonline.com', '/mercadolivre'));
        self::assertSame('https://dd.controleonline.com/webhook/asaas/return/7', WebhookBaseUrl::url('https://dd.controleonline.com', '/asaas/return/7'));
        self::assertSame('https://dd.controleonline.com/oauth/mercadolivre/notifications', WebhookBaseUrl::url('https://dd.controleonline.com', '/mercadolivre'));
    }

    public function testOnlyProductionApiRegistrationsOfTheSamePathAreMoved(): void
    {
        $target = 'https://webhook.controleonline.com/asaas/return/7';
        self::assertTrue(WebhookBaseUrl::isLegacyUrl('https://webhook.controleonline.com/webhook/asaas/return/7', $target));

        self::assertTrue(WebhookBaseUrl::isLegacyUrl('https://api.controleonline.com/webhook/asaas/return/7', $target));
        self::assertFalse(WebhookBaseUrl::isLegacyUrl($target, $target));
        self::assertFalse(WebhookBaseUrl::isLegacyUrl('https://api.controleonline.com/webhook/asaas/return/8', $target));
        self::assertFalse(WebhookBaseUrl::isLegacyUrl('https://other.example.test/webhook/asaas/return/7', $target));
        self::assertFalse(WebhookBaseUrl::isLegacyUrl(
            'https://api.controleonline.com/webhook/asaas/return/7',
            'https://dd.controleonline.com/webhook/asaas/return/7',
        ));
    }
}
