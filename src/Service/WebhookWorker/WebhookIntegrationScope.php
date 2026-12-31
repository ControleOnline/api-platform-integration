<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * While a stored webhook is handed to its handler (KernelWebhookDispatcher), remembers which `integration`
 * rows belong to that event, so they can be processed before the event leaves Firebase
 * (api-platform-integration#455). Outside a scope nothing changes for the callers of IntegrationService.
 */
final class WebhookIntegrationScope
{
    /** The Messenger envelope of a row becomes a safety net: it only runs when this request died. */
    public const SAFETY_NET_DELAY_MS = 120_000;

    /** @var array{event: string, rows: list<int>, created: int, domain: ?string}|null */
    private static ?array $current = null;

    public static function begin(string $eventId): void
    {
        self::$current = ['event' => $eventId, 'rows' => [], 'created' => 0, 'domain' => null];
    }

    public static function isActive(): bool
    {
        return self::$current !== null;
    }

    public static function record(int $integrationId): void
    {
        if (self::$current !== null && $integrationId > 0 && !in_array($integrationId, self::$current['rows'], true)) {
            self::$current['rows'][] = $integrationId;
        }
    }

    /** Tenant chosen by the handler itself (Mercado Livre looks for the seller in every tenant). */
    public static function useDomain(string $domain): void
    {
        if (self::$current !== null) {
            self::$current['domain'] = $domain;
        }
    }

    /**
     * Idempotence key for handlers that queue without a provider event id (Asaas, ClickSign, WhatsApp):
     * the n-th row of the same event has the same key when the event is tried again.
     */
    public static function nextRowKey(): ?string
    {
        return self::$current === null ? null : sprintf('inbox:%s:%d', self::$current['event'], ++self::$current['created']);
    }

    /** @return array{rows: list<int>, domain: ?string} */
    public static function end(): array
    {
        $scope = self::$current;
        self::$current = null;

        return ['rows' => $scope['rows'] ?? [], 'domain' => $scope['domain'] ?? null];
    }
}
