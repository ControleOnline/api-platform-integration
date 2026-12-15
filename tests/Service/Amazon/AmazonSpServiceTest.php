<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpConnectionStore;
use ControleOnline\Service\Amazon\AmazonSpOAuthState;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\Client\AmazonSpClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class AmazonSpServiceTest extends TestCase
{
    public function testSellerAlreadyLinkedToAnotherCompanyIsRefusedBeforeTokenExchange(): void
    {
        $company = $this->company(7);
        $store = $this->createMock(AmazonSpConnectionStore::class);
        $store->method('findCompanyBySellerId')->with('A1SELLER')->willReturn($this->company(8));
        $store->expects(self::never())->method('storeConnection');
        $client = $this->createMock(AmazonSpClient::class);
        $client->expects(self::never())->method('exchangeAuthorizationCode');

        $result = $this->service($company, $store, $client)->connectViaOAuthCode(['provider_id' => 7], 'code', 'A1SELLER');

        self::assertSame('seller_already_linked', $result['error']);
    }

    public function testSuccessfulConsentStoresSellerConnectionForStateCompany(): void
    {
        $company = $this->company(7);
        $store = $this->createMock(AmazonSpConnectionStore::class);
        $store->method('findCompanyBySellerId')->willReturn(null);
        $store->method('appCredential')->willReturnMap([
            [$company, AmazonSpConnectionStore::CLIENT_ID, 'cid'],
            [$company, AmazonSpConnectionStore::CLIENT_SECRET, 'secret'],
        ]);
        $store->expects(self::once())->method('storeConnection')->with($company, 'Atzr|rt', 'A1SELLER');
        $client = $this->createMock(AmazonSpClient::class);
        $client->expects(self::once())->method('exchangeAuthorizationCode')
            ->with('cid', 'secret', 'code', 'https://api/oauth/amazon/return')
            ->willReturn(['success' => true, 'access_token' => 'Atza|at', 'refresh_token' => 'Atzr|rt', 'expires_in' => 3600]);

        $result = $this->service($company, $store, $client)->connectViaOAuthCode(
            ['provider_id' => 7, 'redirect_uri' => 'https://api/oauth/amazon/return', 'return_url' => '/integrations-page'],
            'code',
            'A1SELLER'
        );

        self::assertTrue($result['success']);
        self::assertArrayNotHasKey('refresh_token', $result);
    }

    public function testCallRefreshesExpiredTokenWithCompanyCredentials(): void
    {
        $company = $this->company(7);
        $store = $this->createMock(AmazonSpConnectionStore::class);
        $store->method('isConnected')->willReturn(true);
        $store->method('cachedAccessToken')->willReturn('');
        $store->method('refreshToken')->willReturn('Atzr|rt');
        $store->method('region')->willReturn('na');
        $store->method('appCredential')->willReturnOnConsecutiveCalls('cid', 'secret');
        $store->expects(self::once())->method('storeAccessToken')->with($company, 'Atza|fresh', 3600);
        $client = $this->createMock(AmazonSpClient::class);
        $client->method('refreshAccessToken')->with('cid', 'secret', 'Atzr|rt')
            ->willReturn(['success' => true, 'access_token' => 'Atza|fresh', 'expires_in' => 3600]);
        $client->expects(self::once())->method('request')->with('GET', 'na', '/orders/v0/orders', 'Atza|fresh', [])
            ->willReturn(['success' => true, 'status' => 200, 'data' => []]);

        self::assertTrue($this->service($company, $store, $client)->call($company, 'GET', '/orders/v0/orders')['success']);
    }

    public function testDisconnectedCompanyNeverReachesAmazon(): void
    {
        $company = $this->company(7);
        $store = $this->createStub(AmazonSpConnectionStore::class);
        $store->method('isConnected')->willReturn(false);
        $client = $this->createMock(AmazonSpClient::class);
        $client->expects(self::never())->method('request');

        self::assertSame('not_connected', $this->service($company, $store, $client)->call($company, 'GET', '/x')['error']);
    }

    private function service(People $company, AmazonSpConnectionStore $store, AmazonSpClient $client): AmazonSpService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(
            static fn (string $class, mixed $id): ?People => (int) $id === (int) $company->getId() ? $company : null
        );

        return new AmazonSpService($entityManager, $client, $store, new AmazonSpOAuthState());
    }

    private function company(int $id): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);

        return $company;
    }
}
