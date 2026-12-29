<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\WebhookInbox\WebhookEvent;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Same as KernelWebhookDispatcher but over HTTP to the API (WEBHOOK_REPLAY_TARGET), for a worker
 * that does not carry the whole application.
 */
final class HttpWebhookDispatcher implements WebhookDispatcher
{
    private ClientInterface $http;

    public function __construct(private readonly string $target, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false]);
    }

    public function dispatch(string $id, array $event): array
    {
        $query = (string) ($event['query'] ?? '');
        $headers = array_map('strval', (array) ($event['headers'] ?? []));
        $headers[KernelWebhookDispatcher::REPLAY_HEADER] = $id;
        try {
            $response = $this->http->request((string) ($event['method'] ?? 'POST'), rtrim($this->target, '/') . '/' . ltrim((string) ($event['path'] ?? ''), '/') . ($query !== '' ? '?' . $query : ''), [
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
}
