<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Shopee;

use ControleOnline\Service\Client\ShopeeClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ShopeeClientTest extends TestCase
{
    private const NOW = 1765000000;

    public function testShopCallIsSignedWithPartnerPathTimestampTokenAndShop(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$seen): MockResponse {
            $seen[] = [$method, $url];

            return new MockResponse((string) json_encode(['error' => '', 'response' => ['item' => []]]));
        });

        $result = $this->client($http)->request('GET', '/api/v2/product/get_item_list', $this->credentials(), [
            'query' => ['offset' => 0, 'item_status' => ['NORMAL', 'UNLIST'], 'cursor' => null],
        ]);

        self::assertTrue($result['success']);
        parse_str((string) parse_url($seen[0][1], PHP_URL_QUERY), $query);
        $expected = hash_hmac('sha256', '1001/api/v2/product/get_item_list' . self::NOW . 'AT-1' . '555', 'partner-key');
        self::assertSame($expected, $query['sign']);
        self::assertSame((string) self::NOW, $query['timestamp']);
        self::assertSame('555', $query['shop_id']);
        self::assertStringContainsString('item_status=NORMAL&item_status=UNLIST', $seen[0][1]);
        self::assertStringNotContainsString('cursor=', $seen[0][1]);
    }

    public function testTokenExchangeUsesPublicSignatureWithoutAccessToken(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['url' => $url, 'body' => $options['body'] ?? ''];

            return new MockResponse((string) json_encode([
                'error' => '', 'access_token' => 'AT-NEW', 'refresh_token' => 'RT-NEW', 'expire_in' => 14400,
            ]));
        });

        $result = $this->client($http)->exchangeToken('1001', 'partner-key', 'CODE', 555);

        self::assertTrue($result['success']);
        self::assertSame('RT-NEW', $result['refresh_token']);
        parse_str((string) parse_url($seen['url'], PHP_URL_QUERY), $query);
        self::assertSame(hash_hmac('sha256', '1001/api/v2/auth/token/get' . self::NOW, 'partner-key'), $query['sign']);
        self::assertArrayNotHasKey('access_token', $query);
        self::assertSame(['code' => 'CODE', 'shop_id' => 555, 'partner_id' => 1001], json_decode($seen['body'], true));
    }

    public function testImageUploadIsMultipartSignedPubliclyAndReturnsTheImageId(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['url' => $url, 'body' => $options['body'] ?? '', 'headers' => $options['normalized_headers']['content-type'][0] ?? ''];

            return new MockResponse((string) json_encode(['error' => '', 'response' => ['image_info' => ['image_id' => 'sg-img-1']]]));
        });

        $result = $this->client($http)->uploadImage('1001', 'partner-key', 'BYTES', 'a b.jpg');

        self::assertSame(['success' => true, 'image_id' => 'sg-img-1'], $result);
        parse_str((string) parse_url($seen['url'], PHP_URL_QUERY), $query);
        self::assertSame(hash_hmac('sha256', '1001/api/v2/media_space/upload_image' . self::NOW, 'partner-key'), $query['sign']);
        self::assertArrayNotHasKey('access_token', $query);
        self::assertStringContainsString('multipart/form-data; boundary=', $seen['headers']);
        self::assertStringContainsString('name="image"; filename="a_b.jpg"', $seen['body']);
        self::assertStringContainsString("\r\n\r\nBYTES\r\n--", $seen['body']);
    }

    public function testThrottledRequestIsRetriedThenSucceeds(): void
    {
        $responses = [
            new MockResponse('{"error":"error_too_many_request","message":"slow down"}', ['http_code' => 429, 'response_headers' => ['retry-after' => '2']]),
            new MockResponse('{"error":"","response":{"ok":true}}'),
        ];
        $sleeps = [];
        $client = new ShopeeClient(new MockHttpClient($responses), null, static function (float $s) use (&$sleeps): void {
            $sleeps[] = $s;
        }, static fn (): int => self::NOW);

        $result = $client->request('GET', '/api/v2/shop/get_shop_info', $this->credentials());

        self::assertTrue($result['success']);
        self::assertSame([2.0], $sleeps);
    }

    public function testShopeeErrorInHttp200IsAFailureWithItsCode(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"invalid_acceess_token","message":"Invalid access_token."}'));

        $result = $this->client($http)->request('GET', '/api/v2/product/get_item_list', $this->credentials());

        self::assertFalse($result['success']);
        self::assertContains($result['error'], ShopeeClient::TOKEN_ERRORS);
    }

    public function testMissingCredentialsNeverReachShopee(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => throw new \LogicException('must not be called'));

        $result = $this->client($http)->request('GET', '/api/v2/x', ['partner_id' => '1001', 'partner_key' => 'k', 'shop_id' => '555']);

        self::assertSame('missing_credentials', $result['error']);
    }

    public function testAuthorizationUrlCarriesSignedRedirectWithState(): void
    {
        $url = $this->client(new MockHttpClient())->buildAuthorizationUrl('1001', 'partner-key', 'https://api.example/oauth/shopee/return?state=abc.def')['authorization_url'];

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertStringStartsWith(ShopeeClient::LIVE_HOST . ShopeeClient::AUTH_PARTNER_PATH, $url);
        self::assertSame(hash_hmac('sha256', '1001' . ShopeeClient::AUTH_PARTNER_PATH . self::NOW, 'partner-key'), $query['sign']);
        self::assertSame('https://api.example/oauth/shopee/return?state=abc.def', $query['redirect']);
    }

    private function client(MockHttpClient $http): ShopeeClient
    {
        return new ShopeeClient($http, null, static function (): void {
        }, static fn (): int => self::NOW);
    }

    private function credentials(): array
    {
        return ['partner_id' => '1001', 'partner_key' => 'partner-key', 'access_token' => 'AT-1', 'shop_id' => '555'];
    }
}
