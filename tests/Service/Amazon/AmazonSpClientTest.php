<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Service\Client\AmazonSpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AmazonSpClientTest extends TestCase
{
    public function testRefreshUsesLwaRefreshGrant(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(AmazonSpClient::LWA_TOKEN_URL, $url);
            self::assertSame('grant_type=refresh_token&refresh_token=Atzr%7Crt&client_id=cid&client_secret=secret', $options['body']);

            return new MockResponse((string) json_encode(['access_token' => 'Atza|at', 'expires_in' => 3600]));
        });

        $token = (new AmazonSpClient($http))->refreshAccessToken('cid', 'secret', 'Atzr|rt');

        self::assertTrue($token['success']);
        self::assertSame('Atza|at', $token['access_token']);
    }

    public function testLwaErrorIsReturnedWithoutTokens(): void
    {
        $http = new MockHttpClient(new MockResponse((string) json_encode([
            'error' => 'invalid_grant', 'error_description' => 'The request has an invalid grant parameter',
        ]), ['http_code' => 400]));

        $token = (new AmazonSpClient($http))->exchangeAuthorizationCode('cid', 'secret', 'code', 'https://api/oauth/amazon/return');

        self::assertSame(['success' => false, 'error' => 'invalid_grant', 'message' => 'The request has an invalid grant parameter'], $token);
    }

    public function testRequestUsesRegionalEndpointAccessTokenHeaderAndCommaLists(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertStringStartsWith('https://sellingpartnerapi-na.amazon.com/orders/v0/orders?', $url);
            self::assertStringContainsString('MarketplaceIds=A2Q3Y263D00KWC%2CATVPDKIKX0DER', $url);
            self::assertStringNotContainsString('OrderStatuses', $url);
            self::assertContains('x-amz-access-token: Atza|at', $options['headers']);

            return new MockResponse('{"payload":{"Orders":[]}}');
        });

        $result = (new AmazonSpClient($http))->request('GET', 'na', '/orders/v0/orders', 'Atza|at', [
            'query' => ['MarketplaceIds' => ['A2Q3Y263D00KWC', 'ATVPDKIKX0DER'], 'OrderStatuses' => []],
        ]);

        self::assertTrue($result['success']);
        self::assertSame(['payload' => ['Orders' => []]], $result['data']);
    }

    public function testThrottledRequestIsRetriedHonouringRetryAfter(): void
    {
        $responses = [
            new MockResponse('{"errors":[{"code":"QuotaExceeded"}]}', ['http_code' => 429, 'response_headers' => ['retry-after: 2']]),
            new MockResponse('{"errors":[{"code":"InternalFailure"}]}', ['http_code' => 503]),
            new MockResponse('{"payload":{}}'),
        ];
        $sleeps = [];
        $client = new AmazonSpClient(new MockHttpClient($responses), null, function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $result = $client->request('GET', 'na', '/orders/v0/orders', 'token');

        self::assertTrue($result['success']);
        self::assertSame([2.0, 2.0], $sleeps);
    }

    public function testThrottlingGivesUpAfterMaxAttempts(): void
    {
        $responses = array_fill(0, 3, new MockResponse('{"errors":[{"code":"QuotaExceeded","message":"You exceeded your quota"}]}', ['http_code' => 429]));
        $client = new AmazonSpClient(new MockHttpClient($responses), null, static function (): void {
        });

        $result = $client->request('PATCH', 'na', '/listings/2021-08-01/items/S/SKU', 'token', ['json' => []]);

        self::assertFalse($result['success']);
        self::assertSame(429, $result['status']);
        self::assertSame('QuotaExceeded', $result['error']);
    }

    public function testUnknownRegionIsRejectedWithoutHttpCall(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => self::fail('no request expected'));

        self::assertSame('invalid_region', (new AmazonSpClient($http))->request('GET', 'xx', '/x', 'token')['error']);
    }
}
