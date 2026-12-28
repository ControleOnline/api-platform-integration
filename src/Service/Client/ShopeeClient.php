<?php

declare(strict_types=1);

namespace ControleOnline\Service\Client;

use ControleOnline\Service\LoggerService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shopee Open Platform v2 transport: request signing, OAuth token endpoints and
 * throttling-aware calls.
 *
 * Every call is signed with HMAC-SHA256(partner_key) over
 *   public API: partner_id + path + timestamp
 *   shop API:   partner_id + path + timestamp + access_token + shop_id
 * and the timestamp must be within 5 minutes of Shopee's clock.
 *
 * @see https://open.shopee.com/developer-guide/16
 */
class ShopeeClient
{
    public const LIVE_HOST = 'https://partner.shopeemobile.com';
    public const AUTH_PARTNER_PATH = '/api/v2/shop/auth_partner';
    public const TOKEN_GET_PATH = '/api/v2/auth/token/get';
    public const TOKEN_REFRESH_PATH = '/api/v2/auth/access_token/get';
    public const UPLOAD_IMAGE_PATH = '/api/v2/media_space/upload_image';
    /** Shopee answers with these codes when the access token is no longer valid (sic: "acceess"). */
    public const TOKEN_ERRORS = ['invalid_access_token', 'invalid_acceess_token'];
    private const THROTTLE_ERRORS = ['error_too_many_request', 'too_many_request', 'error_server', 'error_busy'];
    private const MAX_ATTEMPTS = 3;
    private const DEFAULT_RETRY_SECONDS = 1.0;
    private const MAX_RETRY_SECONDS = 10.0;

    private ?LoggerInterface $logger;

    /** @var \Closure(float):void */
    private \Closure $sleeper;

    /** @var \Closure():int */
    private \Closure $clock;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        ?LoggerService $loggerService = null,
        ?\Closure $sleeper = null,
        ?\Closure $clock = null,
    ) {
        $this->logger = $loggerService?->getLogger('Shopee');
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Live host by default; OAUTH_SHOPEE_API_HOST points to the sandbox (partner.test-stable.shopeemobile.com). */
    public function host(): string
    {
        $host = trim((string) ($_ENV['OAUTH_SHOPEE_API_HOST'] ?? $_SERVER['OAUTH_SHOPEE_API_HOST']
            ?? $_ENV['OAUTH_SHOPEE_AUTH_HOST'] ?? $_SERVER['OAUTH_SHOPEE_AUTH_HOST'] ?? ''));

        return rtrim($host !== '' ? $host : self::LIVE_HOST, '/');
    }

    public function sign(string $partnerKey, string $baseString): string
    {
        return hash_hmac('sha256', $baseString, $partnerKey);
    }

    /**
     * Shopee has no OAuth "state" parameter: it appends code and shop_id to the
     * redirect URL, so the signed state travels inside the redirect itself.
     */
    public function buildAuthorizationUrl(string $partnerId, string $partnerKey, string $redirectUri): array
    {
        $timestamp = ($this->clock)();
        $query = [
            'partner_id' => $partnerId,
            'timestamp' => $timestamp,
            'sign' => $this->sign($partnerKey, $partnerId . self::AUTH_PARTNER_PATH . $timestamp),
            'redirect' => $redirectUri,
        ];

        return ['authorization_url' => $this->host() . self::AUTH_PARTNER_PATH . '?' . http_build_query($query)];
    }

    public function exchangeToken(string $partnerId, string $partnerKey, string $code, int $shopId): array
    {
        return $this->requestToken($partnerId, $partnerKey, self::TOKEN_GET_PATH, [
            'code' => $code,
            'shop_id' => $shopId,
            'partner_id' => (int) $partnerId,
        ]);
    }

    /** Refresh tokens rotate: the response carries a new refresh token that must replace the stored one. */
    public function refreshToken(string $partnerId, string $partnerKey, string $refreshToken, int $shopId): array
    {
        return $this->requestToken($partnerId, $partnerKey, self::TOKEN_REFRESH_PATH, [
            'refresh_token' => $refreshToken,
            'shop_id' => $shopId,
            'partner_id' => (int) $partnerId,
        ]);
    }

    /**
     * Calls a shop-level API. Retries HTTP 429/5xx and Shopee throttling codes with backoff.
     *
     * @param array{partner_id?: string, partner_key?: string, access_token?: string, shop_id?: string} $credentials
     * @param array{query?: array<string, mixed>, json?: array<string, mixed>} $options
     * @return array{success: bool, status: int, data: array<string, mixed>, error?: string, message?: string}
     */
    public function request(string $method, string $path, array $credentials, array $options = []): array
    {
        $partnerId = (string) ($credentials['partner_id'] ?? '');
        $partnerKey = (string) ($credentials['partner_key'] ?? '');
        $accessToken = (string) ($credentials['access_token'] ?? '');
        $shopId = (string) ($credentials['shop_id'] ?? '');
        if ($partnerId === '' || $partnerKey === '' || $accessToken === '' || $shopId === '') {
            return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'missing_credentials'];
        }

        return $this->send($method, $path, $options, static fn (int $timestamp): array => [
            'base' => $partnerId . $path . $timestamp . $accessToken . $shopId,
            'query' => ['partner_id' => $partnerId, 'timestamp' => $timestamp, 'access_token' => $accessToken, 'shop_id' => $shopId],
        ], $partnerKey);
    }

    /**
     * Uploads one image to the Shopee media space (public API: signed without shop token), as multipart.
     *
     * @return array{success: bool, image_id?: string, error?: string, message?: string}
     */
    public function uploadImage(string $partnerId, string $partnerKey, string $content, string $filename): array
    {
        if ($partnerId === '' || $partnerKey === '') {
            return ['success' => false, 'error' => 'missing_partner_config'];
        }
        $boundary = 'shopee' . bin2hex(random_bytes(12));
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'image.jpg';
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"{$filename}\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n{$content}\r\n--{$boundary}--\r\n";
        $result = $this->send('POST', self::UPLOAD_IMAGE_PATH, [
            'body' => $body,
            'content_type' => 'multipart/form-data; boundary=' . $boundary,
        ], static fn (int $timestamp): array => [
            'base' => $partnerId . self::UPLOAD_IMAGE_PATH . $timestamp,
            'query' => ['partner_id' => $partnerId, 'timestamp' => $timestamp],
        ], $partnerKey);
        $imageId = trim((string) ($result['data']['response']['image_info']['image_id'] ?? ''));
        if (!$result['success'] || $imageId === '') {
            return ['success' => false, 'error' => (string) ($result['error'] ?? 'upload_failed'), 'message' => (string) ($result['message'] ?? '')];
        }

        return ['success' => true, 'image_id' => $imageId];
    }

    private function requestToken(string $partnerId, string $partnerKey, string $path, array $body): array
    {
        if ($partnerId === '' || $partnerKey === '') {
            return ['success' => false, 'error' => 'missing_partner_config'];
        }
        $result = $this->send('POST', $path, ['json' => $body], static fn (int $timestamp): array => [
            'base' => $partnerId . $path . $timestamp,
            'query' => ['partner_id' => $partnerId, 'timestamp' => $timestamp],
        ], $partnerKey);
        $data = $result['data'];
        if (!$result['success'] || trim((string) ($data['access_token'] ?? '')) === '') {
            return [
                'success' => false,
                'error' => (string) ($result['error'] ?? 'shopee_token_failed'),
                'message' => (string) ($result['message'] ?? ''),
            ];
        }

        return ['success' => true] + $data;
    }

    /** @param \Closure(int):array{base:string,query:array<string,mixed>} $signer */
    private function send(string $method, string $path, array $options, \Closure $signer, string $partnerKey): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            // The signature depends on the timestamp, so each attempt is signed again.
            $signed = $signer(($this->clock)());
            $query = $signed['query'] + ['sign' => $this->sign($partnerKey, $signed['base'])];
            $url = $this->host() . $path . '?' . $this->buildQuery($query + $this->cleanQuery($options['query'] ?? []));
            $request = ['headers' => ['Accept' => 'application/json'], 'timeout' => 30];
            if (array_key_exists('json', $options)) {
                $request['json'] = $options['json'];
            }
            if (isset($options['body'])) {
                $request['body'] = $options['body'];
                $request['headers']['Content-Type'] = (string) ($options['content_type'] ?? 'application/octet-stream');
                $request['timeout'] = 60;
            }
            try {
                $response = $this->httpClient->request($method, $url, $request);
                $status = $response->getStatusCode();
                $content = $response->getContent(false);
                $headers = $response->getHeaders(false);
            } catch (\Throwable $exception) {
                $this->logger?->error('Shopee transport error', ['path' => $path, 'exception' => $exception::class]);

                return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'transport_error'];
            }
            $data = json_decode($content, true);
            $data = is_array($data) ? $data : [];
            $error = trim((string) ($data['error'] ?? ''));
            $throttled = $status === 429 || $status >= 500 || in_array($error, self::THROTTLE_ERRORS, true);
            if ($throttled && $attempt < self::MAX_ATTEMPTS) {
                ($this->sleeper)($this->retryDelay($headers, $attempt));
                continue;
            }
            if ($status >= 200 && $status < 300 && $error === '') {
                return ['success' => true, 'status' => $status, 'data' => $data];
            }
            $code = $error !== '' ? $error : ($status === 429 ? 'error_too_many_request' : 'http_' . $status);
            // Never log the URL (it carries the access token); only path, status and Shopee error code.
            $this->logger?->warning('Shopee request failed', [
                'path' => $path,
                'status' => $status,
                'code' => $code,
                'request_id' => $data['request_id'] ?? null,
            ]);

            return ['success' => false, 'status' => $status, 'data' => $data, 'error' => $code, 'message' => (string) ($data['message'] ?? '')];
        }
    }

    private function retryDelay(array $headers, int $attempt): float
    {
        $retryAfter = $headers['retry-after'][0] ?? null;
        if (is_numeric($retryAfter)) {
            return min(self::MAX_RETRY_SECONDS, max(0.0, (float) $retryAfter));
        }

        return min(self::MAX_RETRY_SECONDS, self::DEFAULT_RETRY_SECONDS * (2 ** ($attempt - 1)));
    }

    private function cleanQuery(array $query): array
    {
        return array_filter($query, static fn ($value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /** List values become repeated keys (item_status=NORMAL&item_status=UNLIST), as Shopee expects. */
    private function buildQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $item = is_bool($item) ? ($item ? 'true' : 'false') : (string) $item;
                $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode($item);
            }
        }

        return implode('&', $pairs);
    }
}
