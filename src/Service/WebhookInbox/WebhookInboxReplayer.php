<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Worker side of the receiver (api-platform-integration#486): reads pending events through the read
 * API of webhook.controleonline.com and replays each one, byte for byte, to the same path on the API
 * (WEBHOOK_REPLAY_TARGET). The current handler processes it and validates the provider signature as
 * before. 2xx -> consolidate (expireAt, no delete); anything else -> failure recorded, retried on the
 * next run, 'dead' after WebhookReceiver::MAX_ATTEMPTS (kept for inspection). When the API is down
 * the events simply stay pending and are replayed when it comes back.
 */
final class WebhookInboxReplayer
{
    public const REPLAY_HEADER = 'X-Webhook-Inbox-Replay';

    private ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false]);
    }

    /** @return array{read: int, consolidated: int, failed: int} */
    public function replay(string $integration, string $inboxBase, string $token, string $target, int $limit = 50): array
    {
        if (!WebhookRoutes::isKnown($integration)) {
            throw new \InvalidArgumentException('Unknown webhook integration: ' . $integration);
        }
        $inboxBase = rtrim($inboxBase, '/');
        $target = rtrim($target, '/');
        if (!self::validBase($inboxBase) || !self::validBase($target)) {
            throw new \InvalidArgumentException('WEBHOOK_INBOX_BASE_URL and WEBHOOK_REPLAY_TARGET must be http(s) URLs');
        }
        if (strtolower((string) parse_url($inboxBase, PHP_URL_HOST)) === strtolower((string) parse_url($target, PHP_URL_HOST))) {
            // Replaying to the receiver would store the event again instead of processing it.
            throw new \InvalidArgumentException('WEBHOOK_REPLAY_TARGET must be the API, not the receiver host');
        }

        $auth = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        $response = $this->http->request('GET', $inboxBase . '/webhook-inbox/' . $integration . '/events?limit=' . max(1, $limit), ['headers' => $auth, 'http_errors' => false]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(sprintf('Webhook inbox read failed for %s: HTTP %d', $integration, $response->getStatusCode()));
        }
        $events = json_decode((string) $response->getBody(), true)['events'] ?? [];

        $result = ['read' => 0, 'consolidated' => 0, 'failed' => 0];
        foreach (is_array($events) ? $events : [] as $event) {
            $id = (string) ($event['id'] ?? '');
            if (preg_match('/^[a-f0-9]{64}$/', $id) !== 1) {
                continue;
            }
            ++$result['read'];
            [$status, $error] = $this->send($target, $id, $event);
            $eventUrl = $inboxBase . '/webhook-inbox/' . $integration . '/events/' . $id;
            if ($status >= 200 && $status < 300) {
                $this->http->request('POST', $eventUrl . '/consolidate', ['headers' => $auth, 'http_errors' => false]);
                ++$result['consolidated'];
            } else {
                $this->http->request('POST', $eventUrl . '/failure', ['headers' => $auth, 'json' => ['status' => $status, 'error' => $error], 'http_errors' => false]);
                ++$result['failed'];
            }
        }

        return $result;
    }

    /** @return array{0: int, 1: string} HTTP status of the API handler (0 = unreachable) and error excerpt */
    private function send(string $target, string $id, array $event): array
    {
        $path = '/' . ltrim((string) ($event['path'] ?? ''), '/');
        $query = (string) ($event['query'] ?? '');
        $headers = is_array($event['headers'] ?? null) ? $event['headers'] : [];
        $headers[self::REPLAY_HEADER] = $id;

        try {
            $response = $this->http->request((string) ($event['method'] ?? 'POST'), $target . $path . ($query !== '' ? '?' . $query : ''), [
                'headers' => $headers,
                'body' => WebhookEvent::bodyOf($event),
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (\Throwable $exception) {
            return [0, $exception->getMessage()];
        }
        $status = $response->getStatusCode();

        return [$status, $status >= 200 && $status < 300 ? '' : mb_substr((string) $response->getBody(), 0, 300)];
    }

    private static function validBase(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) && ($parts['host'] ?? '') !== '';
    }
}
