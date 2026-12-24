<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Client\MercadoLivreOAuthRequests;
use PHPUnit\Framework\TestCase;

/**
 * Token endpoint requests extracted from MercadoLivreClient (api-platform-mcp#230).
 * Self-contained: the trait only needs httpClient, logger and decodeResponseBody().
 */
final class MercadoLivreOAuthRequestsTest extends TestCase
{
    public function testRefreshUsesTheRefreshGrantForm(): void
    {
        $client = $this->client(200, ['access_token' => 'a', 'refresh_token' => 'r']);

        self::assertSame(['access_token' => 'a', 'refresh_token' => 'r'], $client->refreshAccessToken('id', 'secret', 'old'));
        self::assertSame('POST', $client->httpClient->method);
        self::assertSame('https://api.mercadolibre.com/oauth/token', $client->httpClient->url);
        self::assertSame('grant_type=refresh_token&client_id=id&client_secret=secret&refresh_token=old', $client->httpClient->options['body']);
        self::assertSame('application/x-www-form-urlencoded', $client->httpClient->options['headers']['Content-Type']);
    }

    public function testExchangeSendsTheCodeVerifierOnlyWhenPresent(): void
    {
        $client = $this->client(200, ['access_token' => 'a']);
        $client->exchangeAuthorizationCode('id', 'secret', 'code', 'https://app.example/cb', ' verifier ');
        self::assertSame(
            'grant_type=authorization_code&client_id=id&client_secret=secret&code=code&redirect_uri=https%3A%2F%2Fapp.example%2Fcb&code_verifier=verifier',
            $client->httpClient->options['body']
        );

        $client->exchangeAuthorizationCode('id', 'secret', 'code', 'https://app.example/cb');
        self::assertStringNotContainsString('code_verifier', $client->httpClient->options['body']);
    }

    public function testFailureReturnsTheErrorBodyWithStatus(): void
    {
        $result = $this->client(400, ['error' => 'invalid_grant'])->refreshAccessToken('id', 'secret', 'used');

        self::assertSame(['error' => 'invalid_grant', 'status' => 400, '_request_failed' => true], $result);
    }

    public function testTransportExceptionIsReportedInsteadOfThrown(): void
    {
        $result = $this->client(0, [], new \RuntimeException('timeout'))
            ->exchangeAuthorizationCode('id', 'secret', 'code', 'https://app.example/cb');

        self::assertSame(['error' => 'request_exception', 'message' => 'timeout', '_request_failed' => true], $result);
    }

    public function testAuthorizationUrlDropsEmptyExtraParams(): void
    {
        $url = $this->client(200, [])
            ->buildAuthorizationUrl('id', 'https://app.example/cb', 'st', ['code_challenge' => 'c', 'empty' => ''])['authorization_url'];

        self::assertStringEndsWith('?response_type=code&client_id=id&redirect_uri=https%3A%2F%2Fapp.example%2Fcb&state=st&code_challenge=c', $url);
    }

    /** @param array<string, mixed> $body */
    private function client(int $status, array $body, ?\Throwable $failure = null): object
    {
        $http = new class($status, $body, $failure) {
            public string $method = '';
            public string $url = '';
            public array $options = [];

            public function __construct(private int $status, private array $body, private ?\Throwable $failure)
            {
            }

            public function request(string $method, string $url, array $options): object
            {
                [$this->method, $this->url, $this->options] = [$method, $url, $options];
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return new class($this->status, (string) json_encode($this->body)) {
                    public function __construct(private int $status, private string $content)
                    {
                    }

                    public function getStatusCode(): int
                    {
                        return $this->status;
                    }

                    public function getContent(bool $throw = true): string
                    {
                        return $this->content;
                    }
                };
            }
        };

        return new class($http) {
            use MercadoLivreOAuthRequests;

            private ?object $logger = null;

            public function __construct(public object $httpClient)
            {
            }

            private function decodeResponseBody(string $rawBody): array
            {
                return (array) json_decode($rawBody, true);
            }
        };
    }
}
