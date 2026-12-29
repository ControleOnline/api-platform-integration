<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

use ControleOnline\Service\WebhookReceipt;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receiver of webhook.controleonline.com (api-platform-integration#486, mother #455).
 *
 * receive(): provider delivery -> stored in the integration's Firestore -> fast 2xx. When the event
 * cannot be stored the answer is 503, so the provider redelivers instead of the event being lost.
 *
 * api(): read API used by api-community / the worker (bearer WEBHOOK_INBOX_TOKEN):
 *   GET  /webhook-inbox/{integration}/events?limit=50          pending events, oldest first
 *   POST /webhook-inbox/{integration}/events/{id}/consolidate  processed: set expireAt (no delete)
 *   POST /webhook-inbox/{integration}/events/{id}/failure      replay failed: {status, error}
 *   POST /webhook-inbox/{integration}/purge?limit=200          admin maintenance cron: delete expired
 */
final class WebhookReceiver
{
    public const API_PATTERN = '#^/webhook-inbox/([a-z0-9]+)/(events|purge)(?:/([a-f0-9]{64})/(consolidate|failure))?$#';
    public const MAX_ATTEMPTS = 10;
    private const MIN_TOKEN_LENGTH = 32;

    public function __construct(private readonly WebhookInboxStore $store)
    {
    }

    public function receive(Request $request): ?Response
    {
        $integration = WebhookRoutes::match($request->getMethod(), $request->getPathInfo());
        if ($integration === null) {
            return $this->whatsAppVerify($request);
        }

        try {
            $id = $this->store->store(WebhookEvent::fromRequest($integration, $request));
        } catch (\Throwable $exception) {
            error_log(sprintf('[webhook-receiver] %s not stored: %s', $integration, $exception->getMessage()));

            return new JsonResponse(['accepted' => false, 'error' => 'temporarily unavailable'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '30']);
        }

        // Health of the receiver host (C3PO monitor, #390): last stored delivery per integration.
        WebhookReceipt::record($integration, 'stored');

        return new JsonResponse(['accepted' => true, 'id' => $id], WebhookRoutes::acceptedStatus($integration));
    }

    public function api(Request $request): ?Response
    {
        if (preg_match(self::API_PATTERN, $request->getPathInfo(), $m) !== 1) {
            return null;
        }
        $integration = $m[1];
        $resource = $m[2];
        $id = $m[3] ?? '';
        $action = $m[4] ?? '';

        if (!$this->authorized($request)) {
            return new JsonResponse(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        if (!WebhookRoutes::isKnown($integration)) {
            return new JsonResponse(['error' => 'unknown integration'], Response::HTTP_NOT_FOUND);
        }

        try {
            return match (true) {
                $resource === 'events' && $action === '' && $request->isMethod('GET') => new JsonResponse([
                    'integration' => $integration,
                    'events' => $this->store->pending($integration, (int) $request->query->get('limit', 50)),
                ]),
                $action === 'consolidate' && $request->isMethod('POST') => $this->result($this->store->consolidate(
                    $integration,
                    $id,
                    new \DateTimeImmutable('+' . WebhookInboxConfig::retentionDays() . ' days'),
                )),
                $action === 'failure' && $request->isMethod('POST') => $this->failure($integration, $id, $request),
                $resource === 'purge' && $action === '' && $request->isMethod('POST') => new JsonResponse([
                    'deleted' => $this->store->purgeExpired($integration, new \DateTimeImmutable(), (int) $request->query->get('limit', 200)),
                ]),
                default => new JsonResponse(['error' => 'method not allowed'], Response::HTTP_METHOD_NOT_ALLOWED),
            };
        } catch (\Throwable $exception) {
            error_log(sprintf('[webhook-inbox] %s %s failed: %s', $integration, $resource, $exception->getMessage()));

            return new JsonResponse(['error' => 'store unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Meta subscription handshake (#491): GET /webhook/whatsapp-cloud?hub.mode=subscribe&hub.verify_token=…
     * The receiver host has no tenant database, so it answers with WHATSAPP_CLOUD_VERIFY_TOKEN (the same
     * env fallback the API handler uses). Without the env the request goes to the regular handler.
     */
    private function whatsAppVerify(Request $request): ?Response
    {
        if (!$request->isMethod('GET') || $request->getPathInfo() !== '/webhook/whatsapp-cloud') {
            return null;
        }
        $expected = WebhookInboxConfig::env('WHATSAPP_CLOUD_VERIFY_TOKEN');
        if ($expected === '') {
            return null;
        }
        // PHP turns the "hub.mode" query keys into "hub_mode".
        $mode = (string) $request->query->get('hub_mode', '');
        $token = (string) $request->query->get('hub_verify_token', '');
        if ($mode === 'subscribe' && hash_equals($expected, $token)) {
            return new Response((string) $request->query->get('hub_challenge', ''), Response::HTTP_OK, ['Content-Type' => 'text/plain']);
        }

        return new Response('Forbidden', Response::HTTP_FORBIDDEN);
    }

    private function failure(string $integration, string $id, Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];

        return $this->result($this->store->recordFailure(
            $integration,
            $id,
            (int) ($body['status'] ?? 0),
            (string) ($body['error'] ?? ''),
            self::MAX_ATTEMPTS,
        ));
    }

    private function result(bool $found): Response
    {
        return $found
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => 'event not found'], Response::HTTP_NOT_FOUND);
    }

    private function authorized(Request $request): bool
    {
        $token = WebhookInboxConfig::token();
        if (strlen($token) < self::MIN_TOKEN_LENGTH) {
            // Read API disabled until a strong token is configured.
            return false;
        }
        $header = (string) $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') && hash_equals($token, substr($header, 7));
    }
}
