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
}
