<?php

declare(strict_types=1);

namespace WebhookWorkerService;

use ControleOnline\Service\WebhookWorker\WebhookBatchProcessor;
use ControleOnline\Service\WebhookWorker\WorkerSignature;
use GuzzleHttp\ClientInterface;

/** Signed call to POST {WORKER_API_URL}/webhook/internal/v1/events (contract: WebhookBatchProcessor). */
final class ApiClient
{
    public const PATH = '/webhook/internal/v1/events';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $secret,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array{status: int, body: ?array} status 0 = API unreachable
     */
    public function send(array $events): array
    {
        $body = (string) json_encode(['version' => WebhookBatchProcessor::VERSION, 'events' => $events], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . self::PATH, [
                'headers' => ['Content-Type' => 'application/json'] + WorkerSignature::headers($this->secret, $body),
                'body' => $body,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (\Throwable) {
            return ['status' => 0, 'body' => null];
        }
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : null];
    }
}
