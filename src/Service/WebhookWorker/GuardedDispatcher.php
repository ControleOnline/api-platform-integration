<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * The batch endpoint rebuilds HTTP requests from data sent over the network: only the public webhook
 * routes of each provider may be rebuilt, never another route of the API.
 */
final class GuardedDispatcher implements WebhookDispatcher
{
    /** Same table as webhook-receiver/src/Receiver.php (a test keeps both equal). */
    public const ROUTES = [
        '#^/webhook/ifood$#' => 'ifood',
        '#^/webhook/99food$#' => 'food99',
        '#^/webhook/uber$#' => 'uber',
        '#^/webhook/whatsapp$#' => 'whatsapp',
        '#^/webhook/whatsapp-cloud$#' => 'whatsapp_cloud',
        '#^/(webhook/github|github/webhook|oauth/github/notifications)$#' => 'github',
        '#^/webhook/asaas/return/[^/]+$#' => 'asaas',
        '#^/webhook/clicksign$#' => 'clicksign',
        '#^/webhook/transcription$#' => 'transcription',
        '#^/oauth/mercadolivre/notifications$#' => 'mercadolivre',
        '#^/[^/]+/oauth/mercadolivre/notifications$#' => 'mercadolivre',
    ];

    public function __construct(private readonly WebhookDispatcher $inner)
    {
    }

    public function dispatch(string $id, array $event): array
    {
        $path = '/' . ltrim((string) ($event['path'] ?? ''), '/');
        $allowed = strtoupper((string) ($event['method'] ?? '')) === 'POST' && !str_contains($path, '..')
            && array_filter(
                self::ROUTES,
                static fn (string $provider, string $pattern): bool => $provider === ($event['provider'] ?? '') && preg_match($pattern, $path) === 1,
                ARRAY_FILTER_USE_BOTH,
            ) !== [];

        return $allowed ? $this->inner->dispatch($id, $event) : [422, 'route not allowed for this provider'];
    }
}
