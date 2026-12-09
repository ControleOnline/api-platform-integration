<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpConnectionStore;
use ControleOnline\Service\Amazon\AmazonSpFeedOperations;
use ControleOnline\Service\Amazon\AmazonSpListingOperations;
use ControleOnline\Service\Amazon\AmazonSpOrderOperations;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\Mcp\AmazonMcpProvider;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Tenant isolation: a user only reaches Amazon data of companies it can access and that own a connection. */
final class AmazonMcpProviderTest extends TestCase
{
    public function testCompanyOutsideUserScopeIsRejectedBeforeAnyAmazonCall(): void
    {
        $listings = $this->createMock(AmazonSpListingOperations::class);
        $listings->expects(self::never())->method('updateQuantity');
        $provider = $this->provider(accessible: [7], connected: [7, 8], listings: $listings);

        $this->expectExceptionMessage('Company is not accessible to the current user');
        $provider->updateListingQuantity(8, 'SKU-1', 5);
    }

    public function testAccessibleCompanyWithoutOwnConnectionIsRejected(): void
    {
        $orders = $this->createMock(AmazonSpOrderOperations::class);
        $orders->expects(self::never())->method('listOrders');
        $provider = $this->provider(accessible: [7, 9], connected: [7], orders: $orders);

        $this->expectExceptionMessage('Amazon is not connected for this company');
        $provider->listOrders(9);
    }

    public function testCallsRunWithTheRequestedCompanyOnly(): void
    {
        $orders = $this->createMock(AmazonSpOrderOperations::class);
        $orders->expects(self::once())->method('listOrders')
            ->with(self::callback(static fn (People $company): bool => (int) $company->getId() === 7), '2026-12-01', null, 10, [])
            ->willReturn(['success' => true, 'orders' => []]);
        $provider = $this->provider(accessible: [7, 9], connected: [7, 9], orders: $orders);

        self::assertTrue($provider->listOrders(7, '2026-12-01', null, 10)['success']);
    }

    public function testStatusOfAccessibleCompanyNeverExposesTokens(): void
    {
        $service = $this->createStub(AmazonSpService::class);
        $service->method('getConnectionStatus')->willReturn(['connected' => false, 'seller_id' => null]);
        $provider = $this->provider(accessible: [7], connected: [], service: $service);

        $status = $provider->getStatus(7);

        self::assertSame(7, $status['company_id']);
        self::assertStringNotContainsString('token', strtolower((string) json_encode(array_keys($status))));
    }

    private function provider(
        array $accessible,
        array $connected,
        ?AmazonSpOrderOperations $orders = null,
        ?AmazonSpListingOperations $listings = null,
        ?AmazonSpService $service = null,
    ): AmazonMcpProvider {
        $companies = [];
        foreach ([7, 8, 9] as $id) {
            $company = $this->createStub(People::class);
            $company->method('getId')->willReturn($id);
            $companies[$id] = $company;
        }
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(static fn (string $class, mixed $id): ?People => $companies[(int) $id] ?? null);
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn(array_map(static fn (int $id): People => $companies[$id], $accessible));
        $store = $this->createStub(AmazonSpConnectionStore::class);
        $store->method('isConnected')->willReturnCallback(static fn (People $company): bool => in_array((int) $company->getId(), $connected, true));
        $service ??= $this->createStub(AmazonSpService::class);
        $service->method('store')->willReturn($store);

        return new AmazonMcpProvider(
            $entityManager,
            $roles,
            $service,
            $orders ?? $this->createStub(AmazonSpOrderOperations::class),
            $listings ?? $this->createStub(AmazonSpListingOperations::class),
            $this->createStub(AmazonSpFeedOperations::class),
        );
    }
}
