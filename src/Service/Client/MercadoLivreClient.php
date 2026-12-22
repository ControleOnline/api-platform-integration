<?php

namespace ControleOnline\Service\Client;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\LoggerService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class MercadoLivreClient
{
    private const API_BASE_URL = 'https://api.mercadolibre.com';
    private const DEFAULT_AUTHORIZATION_URL = 'https://auth.mercadolivre.com.br/authorization';
    private const TOKEN_URL = 'https://api.mercadolibre.com/oauth/token';

    private ?LoggerInterface $logger = null;

    /**
     * Renews the seller access token when the API answers 401. Registered by
     * MercadoLivreService, which owns token persistence (the refresh token is
     * single-use and rotates on every renewal). Returns true when a new
     * access token was stored.
     *
     * @var (callable(People): bool)|null
     */
    private $tokenRefresher = null;

    private ?array $lastError = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ConfigService $configService,
        private readonly ?LoggerService $loggerService = null,
    ) {
        $this->logger = $this->loggerService?->getLogger('MercadoLivre');
    }

    /** @param (callable(People): bool)|null $refresher */
    public function setTokenRefresher(?callable $refresher): void
    {
        $this->tokenRefresher = $refresher;
    }

    public function getCurrentUser(?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/users/me', [], $provider);
    }

    public function getUser(string $userId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/users/' . rawurlencode($userId), [], $provider);
    }

    public function searchUserItems(string $userId, ?People $provider = null, int $offset = 0, int $limit = 50): ?array
    {
        return $this->requestApi('GET', '/users/' . rawurlencode($userId) . '/items/search', [
            'query' => [
                'offset' => max(0, $offset),
                'limit' => min(100, max(1, $limit)),
            ],
        ], $provider);
    }

    public function getItem(string $itemId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/items/' . rawurlencode($itemId), [], $provider);
    }

    public function getItemDescription(string $itemId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/items/' . rawurlencode($itemId) . '/description', [], $provider);
    }

    public function getCategory(string $categoryId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/categories/' . rawurlencode($categoryId), [], $provider);
    }

    public function downloadPublicFile(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => [
                    'Accept' => 'image/*,*/*;q=0.8',
                ],
                'timeout' => 20,
                'max_duration' => 35,
            ]);

            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $this->logger?->warning('Mercado Livre file download failed', [
                    'url' => $url,
                    'status' => $status,
                ]);

                return null;
            }

            $headers = $response->getHeaders(false);
            $contentType = strtolower(trim((string) ($headers['content-type'][0] ?? 'application/octet-stream')));
            $content = $response->getContent(false);
            if ($content === '') {
                return null;
            }

            return [
                'content' => $content,
                'content_type' => $contentType,
            ];
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre file download exception', [
                'url' => $url,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    public function getShipment(string $shipmentId, ?People $provider = null): ?array
    {
        $shipmentId = trim($shipmentId);
        if ($shipmentId === '') {
            return null;
        }

        return $this->requestApi('GET', '/shipments/' . rawurlencode($shipmentId), [
            'headers' => ['X-Format-New' => 'true'],
        ], $provider);
    }

    /**
     * Downloads shipping labels (up to 50 shipments per call).
     *
     * @param list<string> $shipmentIds
     * @return array{content: string, content_type: string}|array{error: string, status: int, body: mixed}|null
     *
     * @see https://developers.mercadolivre.com.br/pt_br/mercado-envios-2
     */
    public function getShipmentLabels(array $shipmentIds, string $responseType = 'pdf', ?People $provider = null): ?array
    {
        $shipmentIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $shipmentIds
        ), static fn (string $id): bool => $id !== '')));
        if ($shipmentIds === [] || count($shipmentIds) > 50) {
            return null;
        }

        $responseType = $responseType === 'zpl2' ? 'zpl2' : 'pdf';

        try {
            $allowRefresh = true;
            do {
                $headers = ['Accept' => $responseType === 'pdf' ? 'application/pdf,*/*;q=0.8' : '*/*'];
                $token = $this->resolveAccessToken($provider);
                if ($token !== '') {
                    $headers['Authorization'] = 'Bearer ' . $token;
                }

                $response = $this->httpClient->request('GET', self::API_BASE_URL . '/shipment_labels', [
                    'headers' => $headers,
                    'query' => [
                        'shipment_ids' => implode(',', $shipmentIds),
                        'response_type' => $responseType,
                    ],
                    'timeout' => 30,
                    'max_duration' => 60,
                ]);

                $status = $response->getStatusCode();
                $retry = $status === 401 && $allowRefresh && $this->refreshProviderToken($provider);
                $allowRefresh = false;
            } while ($retry);
            $content = $response->getContent(false);
            if ($status < 200 || $status >= 300) {
                $body = json_decode($content, true);
                $this->logger?->warning('Mercado Livre shipment labels request failed', [
                    'status' => $status,
                    'shipments' => $shipmentIds,
                    'body' => $body,
                ]);

                return ['error' => 'labels_request_failed', 'status' => $status, 'body' => $body];
            }

            $contentType = strtolower(trim((string) ($response->getHeaders(false)['content-type'][0] ?? '')));

            return [
                'content' => $content,
                'content_type' => $contentType !== '' ? $contentType : ($responseType === 'pdf' ? 'application/pdf' : 'application/octet-stream'),
            ];
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre shipment labels exception', [
                'shipments' => $shipmentIds,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    public function getOrder(string $orderId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/orders/' . rawurlencode($orderId), [], $provider);
    }

    /**
     * Search seller orders (Mercado Livre Orders API).
     *
     * @param array<string, scalar|null> $query
     */
    public function searchOrders(string $sellerId, array $query = [], ?People $provider = null): ?array
    {
        $sellerId = trim($sellerId);
        if ($sellerId === '') {
            return null;
        }

        $params = array_merge([
            'seller' => $sellerId,
            'sort' => 'date_desc',
            'offset' => 0,
            'limit' => 50,
        ], $query);

        return $this->requestApi('GET', '/orders/search', [
            'query' => $params,
        ], $provider);
    }

    /**
     * Updates listing available_quantity on Mercado Livre.
     * @see https://developers.mercadolivre.com.br/pt_br/estoque
     */
    public function updateItemAvailableQuantity(string $itemId, int $availableQuantity, ?People $provider = null): ?array
    {
        $itemId = trim($itemId);
        if ($itemId === '') {
            return null;
        }
        if ($availableQuantity < 0) {
            return null;
        }

        return $this->requestApi('PUT', '/items/' . rawurlencode($itemId), [
            'json' => [
                'available_quantity' => $availableQuantity,
            ],
        ], $provider);
    }

    /** Pauses, reactivates or closes a listing ("paused", "active" or "closed"; closed is permanent). */
    public function updateItemStatus(string $itemId, string $status, ?People $provider = null): ?array
    {
        $itemId = trim($itemId);
        if ($itemId === '' || !in_array($status, ['paused', 'active', 'closed'], true)) {
            return null;
        }

        return $this->requestApi('PUT', '/items/' . rawurlencode($itemId), [
            'json' => [
                'status' => $status,
            ],
        ], $provider);
    }

    /** GET /categories/{id}/attributes (required/optional attributes, allowed values). */
    public function getCategoryAttributes(string $categoryId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/categories/' . rawurlencode($categoryId) . '/attributes', [], $provider);
    }

    /**
     * POST /items. Returns status + body so callers can report Mercado Livre
     * validation causes (201 + item on success).
     *
     * @param array<string, mixed> $item
     * @return array{status: int, body: array}
     */
    public function createItem(array $item, ?People $provider = null): array
    {
        return $this->sendWithRefresh('POST', '/items', ['json' => $item], $provider);
    }

    /**
     * POST /items/validate: validates a payload without publishing
     * (204 when valid, 400 with cause list otherwise).
     *
     * @param array<string, mixed> $item
     * @return array{status: int, body: array}
     */
    public function validateItem(array $item, ?People $provider = null): array
    {
        return $this->sendWithRefresh('POST', '/items/validate', ['json' => $item], $provider);
    }

    /**
     * PUT /items/{id} with only the given fields.
     *
     * @param array<string, mixed> $fields
     * @return array{status: int, body: array}
     */
    public function updateItem(string $itemId, array $fields, ?People $provider = null): array
    {
        return $this->sendWithRefresh('PUT', '/items/' . rawurlencode(trim($itemId)), ['json' => $fields], $provider);
    }

    /**
     * Replaces the plain-text description: PUT /items/{id}/description?api_version=2,
     * falling back to POST /items/{id}/description when the item has none yet.
     *
     * @return array{status: int, body: array}
     */
    public function updateItemDescription(string $itemId, string $plainText, ?People $provider = null): array
    {
        $path = '/items/' . rawurlencode(trim($itemId)) . '/description';
        $result = $this->sendWithRefresh('PUT', $path . '?api_version=2', ['json' => ['plain_text' => $plainText]], $provider);
        if ($result['status'] === 404) {
            $result = $this->sendWithRefresh('POST', $path, ['json' => ['plain_text' => $plainText]], $provider);
        }

        return $result;
    }

    /**
     * Clips of a listing with moderation status per site:
     * GET /marketplace/items/{id}/clips (Working with Clips, documented for
     * Global Selling; local sellers may get 403 PolicyAgent).
     *
     * @return array{status: int, body: array}
     */
    public function getItemClips(string $itemId, ?People $provider = null): array
    {
        return $this->sendWithRefresh('GET', '/marketplace/items/' . rawurlencode(trim($itemId)) . '/clips', [], $provider);
    }

    /**
     * Uploads one clip (short vertical video) to an active listing:
     * POST /marketplace/items/{id}/clips/upload, multipart field "file"
     * plus "site_id" (e.g. MLB). The clip enters Mercado Livre moderation
     * (24-48h) before it shows on the listing.
     *
     * @return array{status: int, body: array}
     */
    public function uploadItemClip(string $itemId, string $filename, string $content, string $contentType, string $siteId, ?People $provider = null): array
    {
        return $this->requestMultipart(
            '/marketplace/items/' . rawurlencode(trim($itemId)) . '/clips/upload',
            'file',
            $filename,
            $content,
            $contentType,
            $provider,
            ['site_id' => $siteId]
        );
    }

    /**
     * Seller items carrying this SKU, either in the SELLER_SKU attribute
     * (seller_sku) or in seller_custom_field (sku). Null when the search failed.
     *
     * @return list<string>|null
     */
    public function findSellerItemIdsBySku(string $userId, string $sku, ?People $provider = null): ?array
    {
        $ids = [];
        foreach (['seller_sku', 'sku'] as $param) {
            $result = $this->requestApi('GET', '/users/' . rawurlencode($userId) . '/items/search', [
                'query' => [$param => $sku],
            ], $provider);
            if (!is_array($result)) {
                return null;
            }
            foreach ((array) ($result['results'] ?? []) as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    public function buildAuthorizationUrl(string $clientId, string $redirectUri, string $state, array $extraParams = []): array
    {
        $authorizationBaseUrl = trim((string) ($_ENV['OAUTH_MERCADO_LIVRE_AUTHORIZATION_URL'] ?? $_SERVER['OAUTH_MERCADO_LIVRE_AUTHORIZATION_URL'] ?? ''))
            ?: self::DEFAULT_AUTHORIZATION_URL;

        $authorizationUrl = $authorizationBaseUrl . '?' . http_build_query(array_filter(array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ], $extraParams), static fn($value): bool => $value !== null && $value !== ''), '', '&', PHP_QUERY_RFC3986);

        return [
            'authorization_url' => $authorizationUrl,
            'url' => $authorizationUrl,
            'auth_url' => $authorizationUrl,
            'redirect_uri' => $redirectUri,
        ];
    }

    public function exchangeAuthorizationCode(string $clientId, string $clientSecret, string $code, string $redirectUri, ?string $codeVerifier = null): ?array
    {
        try {
            $body = [
                'grant_type' => 'authorization_code',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ];

            if (trim((string) $codeVerifier) !== '') {
                $body['code_verifier'] = trim((string) $codeVerifier);
            }

            $response = $this->httpClient->request('POST', self::TOKEN_URL, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => http_build_query($body, '', '&', PHP_QUERY_RFC3986),
                'timeout' => 20,
                'max_duration' => 30,
            ]);

            $status = $response->getStatusCode();
            $body = $this->decodeResponseBody((string) $response->getContent(false));
            if ($status < 200 || $status >= 300) {
                $this->logger?->warning('Mercado Livre OAuth token request failed', [
                    'status' => $status,
                    'body' => $body,
                ]);

                return array_merge($body, [
                    'status' => $status,
                    '_request_failed' => true,
                ]);
            }

            return $body;
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre OAuth token request exception', [
                'exception' => $exception,
            ]);

            return [
                'error' => 'request_exception',
                'message' => $exception->getMessage(),
                '_request_failed' => true,
            ];
        }
    }

    public function refreshAccessToken(string $clientId, string $clientSecret, string $refreshToken): ?array
    {
        try {
            $response = $this->httpClient->request('POST', self::TOKEN_URL, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => http_build_query([
                    'grant_type' => 'refresh_token',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'refresh_token' => $refreshToken,
                ], '', '&', PHP_QUERY_RFC3986),
                'timeout' => 20,
                'max_duration' => 30,
            ]);

            $status = $response->getStatusCode();
            $body = $this->decodeResponseBody((string) $response->getContent(false));
            if ($status < 200 || $status >= 300) {
                $this->logger?->warning('Mercado Livre OAuth refresh request failed', [
                    'status' => $status,
                    'body' => $body,
                ]);

                return array_merge($body, [
                    'status' => $status,
                    '_request_failed' => true,
                ]);
            }

            return $body;
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre OAuth refresh request exception', [
                'exception' => $exception,
            ]);

            return [
                'error' => 'request_exception',
                'message' => $exception->getMessage(),
                '_request_failed' => true,
            ];
        }
    }

    /**
     * Pricing automation of a listing: GET|POST|PUT /pricing-automation/items/{item}/automation and GET .../rules
     * (api-platform-integration#427). $suffix is "/automation" or "/rules".
     *
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendPricingAutomation(string $method, string $itemId, string $suffix, ?array $json, ?People $provider = null): array
    {
        $options = $json === null ? [] : ['json' => $json];

        return $this->sendWithRefresh($method, '/pricing-automation/items/' . rawurlencode(trim($itemId)) . $suffix, $options, $provider);
    }

    /**
     * Seller promotions (api-platform-integration#429): GET|POST|DELETE under /seller-promotions, always app_version=v2.
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendSellerPromotions(string $method, string $path, array $query, ?array $json, ?People $provider = null): array
    {
        $options = ['query' => $query + ['app_version' => 'v2']];
        if ($json !== null) {
            // An empty list would be sent as `[]`; the endpoints that take an empty body expect `{}`.
            $options['json'] = $json === [] ? new \stdClass() : $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }

    /**
     * Product Ads (api-platform-integration#430): GET|PUT under /advertising or /marketplace/advertising with the
     * `api-version` header the documentation asks for (1 for the advertiser lookup, 2 for campaigns and ads).
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendAdvertising(string $method, string $path, array $query, ?array $json, string $apiVersion, ?People $provider = null): array
    {
        $options = ['query' => $query, 'headers' => ['api-version' => $apiVersion]];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }

    /**
     * Full / Fulfillment reads (api-platform-integration#431): GET /inventories/{id}/stock/fulfillment,
     * /stock/fulfillment/operations and /marketplace/fbm/.../replenishment. Returns the status and the body so that 206
     * (partial content) is not mistaken for a failure.
     *
     * @param array<string, scalar> $query
     * @return array{status: int, body: array}
     */
    public function sendFulfillment(string $method, string $path, array $query, ?People $provider = null): array
    {
        return $this->sendWithRefresh($method, $path, ['query' => $query], $provider);
    }

    /**
     * Pre-sale questions and post-sale messages (api-platform-integration#432): /questions, /answers, /users/{id}/questions_blacklist
     * and /messages. Returns the status and the body (202 pending_review is not a failure).
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers extra request headers (e.g. X-Public for the pack notes)
     * @return array{status: int, body: array}
     */
    public function sendCommunication(string $method, string $path, array $query, ?array $json, ?People $provider = null, array $headers = []): array
    {
        $options = ['query' => $query];
        if ($headers !== []) {
            $options['headers'] = $headers;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }

    /** Status and body of the last failed API request (null when the last request succeeded). */
    public function getLastError(): ?array
    {
        return $this->lastError;
    }

    public function requestApi(string $method, string $path, array $options = [], ?People $provider = null): ?array
    {
        $this->lastError = null;
        return $this->doRequestApi($method, $path, $options, $provider, true);
    }

    private function doRequestApi(string $method, string $path, array $options, ?People $provider, bool $allowRefresh): ?array
    {
        $headers = array_merge([
            'Accept' => 'application/json',
        ], is_array($options['headers'] ?? null) ? $options['headers'] : []);

        $token = $this->resolveAccessToken($provider);
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $url = str_starts_with($path, 'http') ? $path : self::API_BASE_URL . $path;

        try {
            $response = $this->httpClient->request($method, $url, array_merge($options, [
                'headers' => $headers,
                'timeout' => 20,
                'max_duration' => 35,
            ]));

            $status = $response->getStatusCode();
            $body = $response->toArray(false);

            // ML access tokens live 6 hours; renew once with the stored
            // refresh token and replay the call instead of failing silently.
            if (
                $status === 401
                && $allowRefresh
                && !isset($options['headers']['Authorization'])
                && $this->refreshProviderToken($provider)
            ) {
                return $this->doRequestApi($method, $path, $options, $provider, false);
            }

            if ($status < 200 || $status >= 300) {
                $this->lastError = ['status' => $status, 'body' => $body];
                $this->logger?->warning('Mercado Livre API request failed', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $status,
                    'body' => $body,
                ]);

                return null;
            }

            return is_array($body) ? $body : null;
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre API request exception', [
                'method' => $method,
                'path' => $path,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * Sends a raw body (e.g. the NF-e XML) and returns the HTTP status with the decoded body, success or not.
     *
     * @return array{status: int, body: array}
     */
    public function requestRaw(string $method, string $path, string $body, string $contentType, ?People $provider = null): array
    {
        return $this->sendWithRefresh($method, $path, ['body' => $body, 'headers' => ['Content-Type' => $contentType]], $provider);
    }

    /**
     * Uploads one file as multipart/form-data (field $field).
     *
     * @return array{status: int, body: array}
     */
    /** @param array<string, string> $extraFields plain multipart fields sent alongside the file */
    public function requestMultipart(string $path, string $field, string $filename, string $content, string $contentType, ?People $provider = null, array $extraFields = []): array
    {
        $form = new \Symfony\Component\Mime\Part\Multipart\FormDataPart(array_merge($extraFields, [
            $field => new \Symfony\Component\Mime\Part\DataPart($content, $filename, $contentType),
        ]));

        return $this->sendWithRefresh('POST', $path, [
            'headers' => $form->getPreparedHeaders()->toArray(),
            // String body, not an iterable: a 401 token-refresh retry must
            // be able to replay the exact same multipart payload.
            'body' => $form->bodyToString(),
        ], $provider);
    }

    /** @return array{status: int, body: array} */
    private function sendWithRefresh(string $method, string $path, array $options, ?People $provider): array
    {
        $this->lastError = null;
        $url = str_starts_with($path, 'http') ? $path : self::API_BASE_URL . $path;
        $allowRefresh = true;
        try {
            do {
                $headers = $options['headers'] ?? [];
                $headers['Accept'] = 'application/json';
                $token = $this->resolveAccessToken($provider);
                if ($token !== '') {
                    $headers['Authorization'] = 'Bearer ' . $token;
                }
                $response = $this->httpClient->request($method, $url, array_merge($options, [
                    'headers' => $headers,
                    'timeout' => 30,
                    'max_duration' => 60,
                ]));
                $status = $response->getStatusCode();
                $retry = $status === 401 && $allowRefresh && $this->refreshProviderToken($provider);
                $allowRefresh = false;
            } while ($retry);

            $body = $this->decodeResponseBody($response->getContent(false));
            if ($status < 200 || $status >= 300) {
                $this->lastError = ['status' => $status, 'body' => $body];
                $this->logger?->warning('Mercado Livre API request failed', ['method' => $method, 'path' => $path, 'status' => $status, 'body' => $body]);
            }

            return ['status' => $status, 'body' => $body];
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre API request exception', ['method' => $method, 'path' => $path, 'exception' => $exception->getMessage()]);

            return ['status' => 0, 'body' => ['error' => 'request_exception', 'message' => $exception->getMessage()]];
        }
    }

    private function refreshProviderToken(?People $provider): bool
    {
        if (!$provider instanceof People || $this->tokenRefresher === null) {
            return false;
        }

        try {
            return ($this->tokenRefresher)($provider) === true;
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre token refresh callback failed', [
                'exception' => $exception,
            ]);

            return false;
        }
    }

    private function resolveAccessToken(?People $provider): string
    {
        $token = $provider instanceof People
            ? trim((string) ($this->configService->getConfig($provider, 'mercado-livre-access-token') ?? ''))
            : '';

        if ($token !== '') {
            return $token;
        }

        return trim((string) ($_ENV['OAUTH_MERCADO_LIVRE_ACCESS_TOKEN'] ?? $_SERVER['OAUTH_MERCADO_LIVRE_ACCESS_TOKEN'] ?? ''));
    }

    private function decodeResponseBody(string $rawBody): array
    {
        $rawBody = trim($rawBody);
        if ($rawBody === '') {
            return [];
        }

        $decoded = json_decode($rawBody, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        return ['message' => $rawBody];
    }
}
