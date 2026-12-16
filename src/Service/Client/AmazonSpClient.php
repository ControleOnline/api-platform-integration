<?php

declare(strict_types=1);

namespace ControleOnline\Service\Client;

use ControleOnline\Service\LoggerService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Amazon Selling Partner API transport: Login with Amazon (LWA) tokens plus
 * throttling-aware calls to the regional SP-API endpoints.
 *
 * Since 2023-10-02 SP-API no longer requires AWS SigV4 signing nor IAM roles:
 * only the LWA access token in the x-amz-access-token header.
 * Restricted operations (buyer PII) would additionally require a Restricted
 * Data Token (RDT) and are intentionally not requested here.
 *
 * @see https://developer-docs.amazon.com/sp-api/
 */
class AmazonSpClient
{
    public const LWA_TOKEN_URL = 'https://api.amazon.com/auth/o2/token';
    public const ENDPOINTS = [
        'na' => 'https://sellingpartnerapi-na.amazon.com',
        'eu' => 'https://sellingpartnerapi-eu.amazon.com',
        'fe' => 'https://sellingpartnerapi-fe.amazon.com',
    ];
    private const MAX_ATTEMPTS = 3;
    private const DEFAULT_RETRY_SECONDS = 1.0;
    private const MAX_RETRY_SECONDS = 10.0;

    private ?LoggerInterface $logger;

    /** @var \Closure(float):void */
    private \Closure $sleeper;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        ?LoggerService $loggerService = null,
        ?\Closure $sleeper = null,
    ) {
        $this->logger = $loggerService?->getLogger('Amazon');
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
    }

    public function buildAuthorizationUrl(string $applicationId, string $redirectUri, string $state): array
    {
        $host = trim((string) ($_ENV['OAUTH_AMAZON_AUTH_HOST'] ?? $_SERVER['OAUTH_AMAZON_AUTH_HOST'] ?? ''))
            ?: 'https://sellercentral.amazon.com.br';
        $query = ['application_id' => $applicationId, 'redirect_uri' => $redirectUri, 'state' => $state];
        // Draft (unpublished) apps can only be authorized with version=beta.
        if (filter_var($_ENV['OAUTH_AMAZON_BETA'] ?? $_SERVER['OAUTH_AMAZON_BETA'] ?? false, FILTER_VALIDATE_BOOL)) {
            $query['version'] = 'beta';
        }

        return ['authorization_url' => rtrim($host, '/') . '/apps/authorize/consent?' . http_build_query($query)];
    }

    /** Exchanges the spapi_oauth_code returned by Seller Central for an LWA refresh token. */
    public function exchangeAuthorizationCode(string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        return $this->requestLwaToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);
    }

    public function refreshAccessToken(string $clientId, string $clientSecret, string $refreshToken): array
    {
        return $this->requestLwaToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);
    }

    /**
     * Calls an SP-API operation. Retries 429/5xx with Retry-After or exponential backoff.
     *
     * @param array{query?: array<string, mixed>, json?: array<string, mixed>} $options
     * @return array{success: bool, status: int, data: array<string, mixed>, error?: string, message?: string}
     */
    public function request(string $method, string $region, string $path, string $accessToken, array $options = []): array
    {
        $baseUrl = self::ENDPOINTS[strtolower($region)] ?? null;
        if ($baseUrl === null) {
            return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'invalid_region'];
        }
        $request = [
            'headers' => ['x-amz-access-token' => $accessToken, 'Accept' => 'application/json'],
            'timeout' => 30,
        ];
        if (!empty($options['query'])) {
            $request['query'] = $this->normalizeQuery($options['query']);
        }
        if (array_key_exists('json', $options)) {
            $request['json'] = $options['json'];
        }

        return $this->send($method, $baseUrl . $path, $request, $path);
    }

    /** Uploads a feed document to the pre-signed URL returned by createFeedDocument. */
    public function uploadDocument(string $url, string $content, string $contentType): bool
    {
        return $this->send('PUT', $url, [
            'headers' => ['Content-Type' => $contentType],
            'body' => $content,
            'timeout' => 60,
        ], 'feed-document-upload')['success'];
    }

    /** Downloads a (non-encrypted, optionally gzip) report/feed result document. */
    public function downloadDocument(string $url, ?string $compression = null): ?string
    {
        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => 60]);
            if ($response->getStatusCode() >= 300) {
                return null;
            }
            $content = $response->getContent(false);

            return strtoupper((string) $compression) === 'GZIP' ? (gzdecode($content) ?: null) : $content;
        } catch (\Throwable $exception) {
            $this->logger?->warning('Amazon SP-API document download failed', ['exception' => $exception::class]);

            return null;
        }
    }

    private function requestLwaToken(array $body): array
    {
        $result = $this->send('POST', self::LWA_TOKEN_URL, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'body' => http_build_query($body, '', '&', PHP_QUERY_RFC3986),
            'timeout' => 20,
        ], 'lwa-token');
        if (!$result['success'] || trim((string) ($result['data']['access_token'] ?? '')) === '') {
            return [
                'success' => false,
                'error' => (string) ($result['data']['error'] ?? $result['error'] ?? 'lwa_token_failed'),
                'message' => (string) ($result['data']['error_description'] ?? $result['message'] ?? ''),
            ];
        }

        return ['success' => true] + $result['data'];
    }

    private function send(string $method, string $url, array $request, string $operation): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = $this->httpClient->request($method, $url, $request);
                $status = $response->getStatusCode();
                $content = $response->getContent(false);
                $headers = $response->getHeaders(false);
            } catch (\Throwable $exception) {
                $this->logger?->error('Amazon SP-API transport error', ['operation' => $operation, 'exception' => $exception::class]);

                return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'transport_error'];
            }

            if (($status === 429 || $status >= 500) && $attempt < self::MAX_ATTEMPTS) {
                ($this->sleeper)($this->retryDelay($headers, $attempt));
                continue;
            }

            $data = json_decode($content, true);
            $data = is_array($data) ? $data : [];
            if ($status >= 200 && $status < 300) {
                return ['success' => true, 'status' => $status, 'data' => $data];
            }

            // Never log the request (it carries tokens); only operation, status and Amazon error code.
            $errors = is_array($data['errors'] ?? null) ? $data['errors'] : [];
            $code = (string) ($errors[0]['code'] ?? $data['error'] ?? ($status === 429 ? 'QuotaExceeded' : 'http_' . $status));
            $this->logger?->warning('Amazon SP-API request failed', ['operation' => $operation, 'status' => $status, 'code' => $code]);

            return [
                'success' => false,
                'status' => $status,
                'data' => $data,
                'error' => $code,
                'message' => (string) ($errors[0]['message'] ?? $data['error_description'] ?? ''),
            ];
        }
    }

    private function retryDelay(array $headers, int $attempt): float
    {
        $retryAfter = $headers['retry-after'][0] ?? null;
        if (is_numeric($retryAfter)) {
            return min(self::MAX_RETRY_SECONDS, max(0.0, (float) $retryAfter));
        }
        // x-amzn-RateLimit-Limit is the sustained rate (requests/second) of the operation.
        $rate = $headers['x-amzn-ratelimit-limit'][0] ?? null;
        if (is_numeric($rate) && (float) $rate > 0) {
            return min(self::MAX_RETRY_SECONDS, max(1.0 / (float) $rate, self::DEFAULT_RETRY_SECONDS * (2 ** ($attempt - 1))));
        }

        return min(self::MAX_RETRY_SECONDS, self::DEFAULT_RETRY_SECONDS * (2 ** ($attempt - 1)));
    }

    private function normalizeQuery(array $query): array
    {
        $normalized = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            // SP-API expects comma separated lists (e.g. MarketplaceIds=A,B).
            $normalized[$key] = is_array($value) ? implode(',', $value) : $value;
        }

        return $normalized;
    }
}
