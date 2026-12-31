<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * While a stored webhook is handed to its handler (KernelWebhookDispatcher), knows which `integration` rows belong
 * to the event: they get a key made of the event, so an event tried again finds the row of its first try, and the
 * worker waits for them right after deleting the event from Firebase (api-platform-integration#455). Outside a
 * scope nothing changes for the callers of IntegrationService.
 */
final class WebhookIntegrationScope
{
    private static ?string $event = null;
    private static int $created = 0;
    /** @var list<int> */
    private static array $rows = [];
    private static ?string $domain = null;

    public static function begin(string $eventId): void
    {
        self::$event = $eventId;
        self::$created = 0;
        self::$rows = [];
        self::$domain = null;
    }

    public static function isActive(): bool
    {
        return self::$event !== null;
    }

    /** The n-th row of the same event always gets the same key. */
    public static function nextRowKey(): ?string
    {
        return self::$event === null ? null : sprintf('inbox:%s:%d', self::$event, ++self::$created);
    }

    public static function record(int $integrationId): void
    {
        if (self::$event !== null && !in_array($integrationId, self::$rows, true)) {
            self::$rows[] = $integrationId;
        }
    }

    /** Tenant chosen by the handler itself (Mercado Livre looks for the seller in every tenant). */
    public static function useDomain(string $domain): void
    {
        self::$domain = self::$event === null ? null : $domain;
    }

    /** @return array{rows: list<int>, domain: ?string} */
    public static function end(): array
    {
        $scope = ['rows' => self::$rows, 'domain' => self::$domain];
        self::$event = null;
        self::$rows = [];
        self::$domain = null;

        return $scope;
    }
}
