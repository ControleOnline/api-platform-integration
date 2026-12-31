<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * While a stored webhook is handed to its handler (KernelWebhookDispatcher), gives the `integration` rows it
 * writes a key made of the event, so an event tried again finds the row of its first try
 * (api-platform-integration#455). Outside a scope nothing changes for the callers of IntegrationService.
 */
final class WebhookIntegrationScope
{
    private static ?string $event = null;
    private static int $rows = 0;

    public static function begin(string $eventId): void
    {
        self::$event = $eventId;
        self::$rows = 0;
    }

    public static function isActive(): bool
    {
        return self::$event !== null;
    }

    /** The n-th row of the same event always gets the same key. */
    public static function nextRowKey(): ?string
    {
        return self::$event === null ? null : sprintf('inbox:%s:%d', self::$event, ++self::$rows);
    }

    public static function end(): void
    {
        self::$event = null;
    }
}
