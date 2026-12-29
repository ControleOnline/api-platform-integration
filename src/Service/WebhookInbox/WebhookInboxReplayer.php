<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Worker side of the receiver (api-platform-integration#486): reads pending events through the read
 * API of webhook.controleonline.com and replays each one, byte for byte, to the same path on the API
 * (WEBHOOK_REPLAY_TARGET). The current handler processes it and validates the provider signature as
 * before.
 *
 * Outcomes per event:
 *  - 2xx -> consolidate (expireAt, no delete).
 *  - API unavailable (WebhookEvent::TRANSIENT_STATUSES: unreachable, 429, 502/503/504) -> the round of
 *    this integration stops right there and nothing is reported: the events stay pending without
 *    consuming attempts, so an outage of any length is replayed when the API comes back. Stopping
 *    also keeps one run from waiting connect_timeout per event and overlapping the next cron.
 *  - 500 -> ambiguous (API/DB down or a handler bug for this event). It only counts as an attempt
 *    when the same round proves the API healthy (another event got 2xx/4xx); otherwise deferred.
 *  - anything else (4xx...) -> the handler refused the event: failure recorded, retried on the next
 *    run, 'dead' after WebhookReceiver::MAX_ATTEMPTS (kept for inspection).
 */
final class WebhookInboxReplayer
{
    public const REPLAY_HEADER = 'X-Webhook-Inbox-Replay';

    private ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false]);
    }

    /** @return array{read: int, consolidated: int, failed: int, deferred: int, inbox_errors: int} */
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
        $events = array_values(array_filter(
            is_array($events) ? $events : [],
            static fn (mixed $e): bool => is_array($e) && preg_match('/^[a-f0-9]{64}$/', (string) ($e['id'] ?? '')) === 1,
        ));

        $result = ['read' => count($events), 'consolidated' => 0, 'failed' => 0, 'deferred' => 0, 'inbox_errors' => 0];
        $eventsUrl = $inboxBase . '/webhook-inbox/' . $integration . '/events/';
        $healthy = false;
        $ambiguous = [];
        foreach ($events as $index => $event) {
            $id = (string) $event['id'];
            [$status, $error] = $this->send($target, $id, $event);
            if (WebhookEvent::isTransientStatus($status)) {
                // API down: this event and the rest of the batch wait for the next run, untouched.
                $result['deferred'] += count($events) - $index;
                break;
            }
            if ($status === 500) {
                $ambiguous[] = [$id, $status, $error];
                continue;
            }
            $healthy = true;
            if ($status >= 200 && $status < 300) {
                $this->report($eventsUrl . $id . '/consolidate', ['headers' => $auth], $result) && ++$result['consolidated'];
            } else {
                $this->report($eventsUrl . $id . '/failure', ['headers' => $auth, 'json' => ['status' => $status, 'error' => $error]], $result) && ++$result['failed'];
            }
        }
        foreach ($ambiguous as [$id, $status, $error]) {
            if (!$healthy) {
                ++$result['deferred'];
                continue;
            }
            $this->report($eventsUrl . $id . '/failure', ['headers' => $auth, 'json' => ['status' => $status, 'error' => $error]], $result) && ++$result['failed'];
        }

        return $result;
    }

    /**
     * POST to the inbox; a non-2xx answer (Firestore down, event gone) is counted in inbox_errors so the
     * run does not claim a consolidation that was not stored. The event stays pending and is replayed
     * again: the handlers are idempotent per provider event id.
     */
    private function report(string $url, array $options, array &$result): bool
    {
        try {
            $status = $this->http->request('POST', $url, $options + ['http_errors' => false])->getStatusCode();
        } catch (\Throwable) {
            $status = 0;
        }
        if ($status >= 200 && $status < 300) {
            return true;
        }
        ++$result['inbox_errors'];

        return false;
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
