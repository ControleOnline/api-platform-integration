<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\WebhookReceipt;
use PHPUnit\Framework\TestCase;

final class WebhookReceiptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/webhook-receipt-test-' . bin2hex(random_bytes(4));
        $_ENV['WEBHOOK_RECEIPT_DIR'] = $this->dir;
        $_SERVER['WEBHOOK_RECEIPT_DIR'] = $this->dir;
    }

    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_RECEIPT_DIR'], $_SERVER['WEBHOOK_RECEIPT_DIR']);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testRecordsAndReadsLastReceipt(): void
    {
        self::assertNull(WebhookReceipt::last('ifood'));

        WebhookReceipt::record('ifood', 'KEEPALIVE');
        $last = WebhookReceipt::last('ifood');

        self::assertNotNull($last);
        self::assertSame('KEEPALIVE', $last['event_type']);
        self::assertLessThanOrEqual(5, $last['age_seconds']);
        self::assertNull(WebhookReceipt::last('99food'));
    }

    public function testNormalizesFood99AliasesAndRejectsUnknown(): void
    {
        WebhookReceipt::record('Food99', 'orderNew');
        self::assertSame('orderNew', WebhookReceipt::last('99food')['event_type'] ?? null);

        WebhookReceipt::record('unknown-integration', 'x');
        self::assertNull(WebhookReceipt::last('unknown-integration'));
    }

    public function testMaxAgeDefaultsAndEnvOverride(): void
    {
        self::assertSame(900, WebhookReceipt::maxAgeSeconds('ifood'));
        self::assertSame(86400, WebhookReceipt::maxAgeSeconds('99food'));

        $_ENV['WEBHOOK_IFOOD_MAX_AGE_SECONDS'] = '120';
        try {
            self::assertSame(120, WebhookReceipt::maxAgeSeconds('ifood'));
        } finally {
            unset($_ENV['WEBHOOK_IFOOD_MAX_AGE_SECONDS']);
        }
    }
}
