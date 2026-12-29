<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

/**
 * Route table of the webhook receiver (api-platform-integration#486, mother #455).
 *
 * webhook.controleonline.com keeps the same paths the providers already call on the API, so the
 * console change is only the host. Each path maps to one integration slug, and each slug has its own
 * Firebase project/Firestore database (Kim's definition, 23/12). N8N/transcription are out of scope
 * (owner, 28/12 23:23): they stay on the API and are not intercepted here.
 */
final class WebhookRoutes
{
    /** @var array<string, string> regex => integration slug */
    private const ROUTES = [
        '#^/webhook/ifood$#' => 'ifood',
        '#^/webhook/99food$#' => '99food',
        '#^/webhook/uber$#' => 'uber',
        '#^/webhook/whatsapp(-cloud)?$#' => 'whatsapp',
        '#^/webhook/github$#' => 'github',
        '#^/github/webhook$#' => 'github',
        '#^/oauth/github/notifications$#' => 'github',
        '#^/webhook/asaas/return/[^/]+$#' => 'asaas',
        '#^/webhook/clicksign$#' => 'clicksign',
        '#^/oauth/mercadolivre/notifications$#' => 'mercadolivre',
        '#^/[^/]+/oauth/mercadolivre/notifications$#' => 'mercadolivre',
    ];

    /** Providers whose current handler answers 202; the receiver keeps the same status. */
    private const ACCEPTED_202 = ['ifood', 'asaas'];

    public const INTEGRATIONS = ['ifood', '99food', 'uber', 'whatsapp', 'github', 'asaas', 'clicksign', 'mercadolivre'];

    /**
     * Integration slug for an incoming delivery, or null when the receiver must not intercept it.
     * Only POST is stored: GET handshakes (WhatsApp hub.challenge) need the tenant verify token and
     * are left to the regular handler.
     */
    public static function match(string $method, string $path): ?string
    {
        if (strtoupper($method) !== 'POST') {
            return null;
        }
        $path = '/' . ltrim($path, '/');
        foreach (self::ROUTES as $pattern => $integration) {
            if (preg_match($pattern, $path) === 1) {
                return $integration;
            }
        }

        return null;
    }

    public static function isKnown(string $integration): bool
    {
        return in_array($integration, self::INTEGRATIONS, true);
    }

    public static function acceptedStatus(string $integration): int
    {
        return in_array($integration, self::ACCEPTED_202, true) ? 202 : 200;
    }
}
