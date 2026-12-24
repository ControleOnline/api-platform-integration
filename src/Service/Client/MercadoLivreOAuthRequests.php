<?php

namespace ControleOnline\Service\Client;

/**
 * Mercado Livre OAuth: authorization URL and the token endpoint
 * (authorization_code and refresh_token grants). Composed by
 * MercadoLivreClient (api-platform-mcp#230), which provides httpClient, logger
 * and decodeResponseBody().
 */
trait MercadoLivreOAuthRequests
{
    private const DEFAULT_AUTHORIZATION_URL = 'https://auth.mercadolivre.com.br/authorization';
    private const TOKEN_URL = 'https://api.mercadolibre.com/oauth/token';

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

        return $this->requestToken($body, 'token');
    }

    public function refreshAccessToken(string $clientId, string $clientSecret, string $refreshToken): ?array
    {
        return $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ], 'refresh');
    }

    /**
     * POST /oauth/token. Failures return the error body plus status and
     * `_request_failed` instead of throwing, so callers can report the cause.
     *
     * @param array<string, string> $form
     */
    private function requestToken(array $form, string $operation): array
    {
        try {
            $response = $this->httpClient->request('POST', self::TOKEN_URL, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'body' => http_build_query($form, '', '&', PHP_QUERY_RFC3986),
                'timeout' => 20,
                'max_duration' => 30,
            ]);

            $status = $response->getStatusCode();
            $body = $this->decodeResponseBody((string) $response->getContent(false));
            if ($status < 200 || $status >= 300) {
                $this->logger?->warning('Mercado Livre OAuth ' . $operation . ' request failed', [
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
            $this->logger?->error('Mercado Livre OAuth ' . $operation . ' request exception', [
                'exception' => $exception,
            ]);

            return [
                'error' => 'request_exception',
                'message' => $exception->getMessage(),
                '_request_failed' => true,
            ];
        }
    }
}
