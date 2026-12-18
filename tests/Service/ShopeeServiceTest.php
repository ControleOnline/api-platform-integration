<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\ShopeeClient;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeOAuthState;
use ControleOnline\Service\ShopeeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ShopeeServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $_ENV['OAUTH_SHOPEE_STATE_SECRET'] = 'test-state-secret';
    }

    protected function tearDown(): void
    {
        unset($_ENV['OAUTH_SHOPEE_STATE_SECRET']);
    }

    public function testStatusDisconnectedByDefaultNeverExposesTokens(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('isConnected')->willReturn(false);
        $store->method('state')->willReturn([]);

        $status = $this->service($company, $store, $this->createStub(ShopeeClient::class))->getConnectionStatus($company);

        self::assertFalse($status['connected']);
        self::assertSame('shopee', $status['key']);
        self::assertStringNotContainsString('token', strtolower((string) json_encode(array_keys($status))));
    }

    public function testAuthorizationPageRequiresPartnerConfig(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('appCredential')->willReturn('');

        $result = $this->service($company, $store, $this->createStub(ShopeeClient::class))->buildAuthorizationPage($company, 'https://api.example');

        self::assertFalse($result['success']);
        self::assertSame('missing_partner_config', $result['error']);
    }

    public function testAuthorizationRedirectCarriesSignedStateOfTheCompany(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('appCredential')->willReturnMap([
            [$company, ShopeeConnectionStore::PARTNER_ID, '1001'],
            [$company, ShopeeConnectionStore::PARTNER_KEY, 'partner-key'],
        ]);
        $service = $this->service($company, $store, new ShopeeClient(new \Symfony\Component\HttpClient\MockHttpClient()));

        $result = $service->buildAuthorizationPage($company, 'https://api.example', '/integrations-page', 'app.example');
        parse_str((string) parse_url($result['redirect_uri'], PHP_URL_QUERY), $query);
        $state = $service->readOAuthState($query['state']);

        self::assertTrue($result['success']);
        self::assertSame(7, $state['provider_id']);
        self::assertSame('app.example', $state['app_domain']);
        self::assertNull($service->readOAuthState($query['state'] . 'x'), 'tampered state must be rejected');
    }

    public function testOpenRedirectReturnUrlIsRejectedBeforeSigningState(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('appCredential')->willReturn('configured');
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::never())->method('buildAuthorizationUrl');
        $service = $this->service($company, $store, $client);

        foreach (["/\\evil.com", "/\t/evil.com", '//evil.com', 'https://evil.com'] as $url) {
            $result = $service->buildAuthorizationPage($company, 'https://api.example', $url, 'app.example');
            self::assertFalse($result['success'], $url);
            self::assertSame('invalid_return_url', $result['error']);
            self::assertArrayNotHasKey('redirect_uri', $result);
        }
    }

    public function testShopAlreadyLinkedToAnotherCompanyIsRefusedBeforeTokenExchange(): void
    {
        $company = $this->company(7);
        $store = $this->createMock(ShopeeConnectionStore::class);
        $store->method('findCompanyByShopId')->with(555)->willReturn($this->company(8));
        $store->expects(self::never())->method('storeTokens');
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::never())->method('exchangeToken');

        $result = $this->service($company, $store, $client)->connectViaOAuthCode(['provider_id' => 7], 'code', 555);

        self::assertSame('shop_already_linked', $result['error']);
    }

    public function testSuccessfulAuthorizationStoresShopAndTokensForStateCompany(): void
    {
        $company = $this->company(7);
        $store = $this->createMock(ShopeeConnectionStore::class);
        $store->method('findCompanyByShopId')->willReturn(null);
        $store->method('appCredential')->willReturnMap([
            [$company, ShopeeConnectionStore::PARTNER_ID, '1001'],
            [$company, ShopeeConnectionStore::PARTNER_KEY, 'partner-key'],
        ]);
        $store->expects(self::once())->method('storeShopId')->with($company, 555);
        $store->expects(self::once())->method('storeTokens')->with($company, 'AT-1', 'RT-1', 14400);
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::once())->method('exchangeToken')->with('1001', 'partner-key', 'code', 555)
            ->willReturn(['success' => true, 'access_token' => 'AT-1', 'refresh_token' => 'RT-1', 'expire_in' => 14400]);

        $result = $this->service($company, $store, $client)->connectViaOAuthCode(['provider_id' => 7, 'return_url' => '/integrations-page'], 'code', 555);

        self::assertTrue($result['success']);
        self::assertArrayNotHasKey('refresh_token', $result);
        self::assertArrayNotHasKey('access_token', $result);
    }

    public function testExpiredAccessTokenIsRefreshedAndRotatedRefreshTokenStored(): void
    {
        $company = $this->company(7);
        $store = $this->connectedStore($company, cachedToken: '');
        $store->expects(self::once())->method('storeTokens')->with($company, 'AT-FRESH', 'RT-ROTATED', 14400);
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::once())->method('refreshToken')->with('1001', 'partner-key', 'RT-OLD', 555)
            ->willReturn(['success' => true, 'access_token' => 'AT-FRESH', 'refresh_token' => 'RT-ROTATED', 'expire_in' => 14400]);
        $client->expects(self::once())->method('request')
            ->with('GET', '/api/v2/x', self::callback(static fn (array $c): bool => $c['access_token'] === 'AT-FRESH' && $c['shop_id'] === '555'), [])
            ->willReturn(['success' => true, 'status' => 200, 'data' => []]);

        self::assertTrue($this->service($company, $store, $client)->call($company, 'GET', '/api/v2/x')['success']);
    }

    public function testRejectedAccessTokenIsRefreshedOnceAndRetried(): void
    {
        $company = $this->company(7);
        $store = $this->connectedStore($company, cachedToken: 'AT-STALE');
        $store->expects(self::once())->method('storeTokens')->with($company, 'AT-FRESH', 'RT-2', 14400);
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::once())->method('refreshToken')
            ->willReturn(['success' => true, 'access_token' => 'AT-FRESH', 'refresh_token' => 'RT-2', 'expire_in' => 14400]);
        $client->expects(self::exactly(2))->method('request')->willReturnOnConsecutiveCalls(
            ['success' => false, 'status' => 403, 'data' => [], 'error' => 'invalid_access_token'],
            ['success' => true, 'status' => 200, 'data' => ['response' => []]],
        );

        self::assertTrue($this->service($company, $store, $client)->call($company, 'GET', '/api/v2/x')['success']);
    }

    public function testExpiredRefreshTokenReportsFailureWithoutCallingShopApi(): void
    {
        $company = $this->company(7);
        $store = $this->connectedStore($company, cachedToken: '');
        $store->expects(self::once())->method('storeState')->with($company, ['last_error_code' => 'error_auth']);
        $client = $this->createMock(ShopeeClient::class);
        $client->method('refreshToken')->willReturn(['success' => false, 'error' => 'error_auth']);
        $client->expects(self::never())->method('request');

        self::assertSame('token_refresh_failed', $this->service($company, $store, $client)->call($company, 'GET', '/api/v2/x')['error']);
    }

    public function testDisconnectedCompanyNeverReachesShopee(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('isConnected')->willReturn(false);
        $client = $this->createMock(ShopeeClient::class);
        $client->expects(self::never())->method('request');

        self::assertSame('not_connected', $this->service($company, $store, $client)->call($company, 'GET', '/x')['error']);
    }

    private function connectedStore(People $company, string $cachedToken): ShopeeConnectionStore
    {
        $store = $this->createMock(ShopeeConnectionStore::class);
        $store->method('isConnected')->willReturn(true);
        $store->method('cachedAccessToken')->willReturn($cachedToken);
        $store->method('refreshToken')->willReturn('RT-OLD');
        $store->method('shopId')->willReturn(555);
        $store->method('appCredential')->willReturnMap([
            [$company, ShopeeConnectionStore::PARTNER_ID, '1001'],
            [$company, ShopeeConnectionStore::PARTNER_KEY, 'partner-key'],
        ]);

        return $store;
    }

    private function service(People $company, ShopeeConnectionStore $store, ShopeeClient $client): ShopeeService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(
            static fn (string $class, mixed $id): ?People => (int) $id === (int) $company->getId() ? $company : null
        );

        return new ShopeeService($entityManager, $client, $store, new ShopeeOAuthState());
    }

    private function company(int $id): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);

        return $company;
    }
}
