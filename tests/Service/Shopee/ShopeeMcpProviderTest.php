<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\Mcp\ShopeeMcpProvider;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeOrderOperations;
use ControleOnline\Service\Shopee\ShopeeProductOperations;
use ControleOnline\Service\Shopee\ShopeeStockSync;
use ControleOnline\Service\ShopeeService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Tenant isolation: a user only reaches Shopee data of companies it can access and that own a shop connection. */
final class ShopeeMcpProviderTest extends TestCase
{
    public function testCompanyOutsideUserScopeIsRejectedBeforeAnyShopeeWrite(): void
    {
        $products = $this->createMock(ShopeeProductOperations::class);
        $products->expects(self::never())->method('updateStock');
        $provider = $this->provider(accessible: [7], connected: [7, 8], products: $products);

        $this->expectExceptionMessage('Company is not accessible to the current user');
        $provider->updateStock(8, 100, 0, 5);
    }

    public function testCompanyOutsideUserScopeCannotReadOrders(): void
    {
        $orders = $this->createMock(ShopeeOrderOperations::class);
        $orders->expects(self::never())->method('getOrder');
        $provider = $this->provider(accessible: [7], connected: [7, 8], orders: $orders);

        $this->expectExceptionMessage('Company is not accessible to the current user');
        $provider->getOrder(8, '2512090001');
    }

    public function testAccessibleCompanyWithoutOwnConnectionIsRejected(): void
    {
        $stockSync = $this->createMock(ShopeeStockSync::class);
        $stockSync->expects(self::never())->method('syncStock');
        $provider = $this->provider(accessible: [7, 9], connected: [7], stockSync: $stockSync);

        // Company 9 must not borrow company 7's shop even though the user reaches both.
        $this->expectExceptionMessage('Shopee is not connected for this company');
        $provider->syncStock(9);
    }

    public function testCallsRunWithTheRequestedCompanyOnly(): void
    {
        $orders = $this->createMock(ShopeeOrderOperations::class);
        $orders->expects(self::once())->method('listOrders')
            ->with(self::callback(static fn (People $company): bool => (int) $company->getId() === 9), '2026-12-01', null, null, 10, 'READY_TO_SHIP')
            ->willReturn(['success' => true, 'orders' => []]);
        $provider = $this->provider(accessible: [7, 9], connected: [7, 9], orders: $orders);

        self::assertTrue($provider->listOrders(9, '2026-12-01', null, null, 10, 'READY_TO_SHIP')['success']);
    }

    public function testStatusOfAccessibleCompanyNeverExposesTokens(): void
    {
        $service = $this->createStub(ShopeeService::class);
        $service->method('getConnectionStatus')->willReturn(['connected' => false, 'shop_id' => null]);
        $provider = $this->provider(accessible: [7], connected: [], service: $service);

        $status = $provider->getStatus(7);

        self::assertSame(7, $status['company_id']);
        self::assertStringNotContainsString('token', strtolower((string) json_encode(array_keys($status))));
    }

    private function provider(
        array $accessible,
        array $connected,
        ?ShopeeProductOperations $products = null,
        ?ShopeeOrderOperations $orders = null,
        ?ShopeeStockSync $stockSync = null,
        ?ShopeeService $service = null,
    ): ShopeeMcpProvider {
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
        $store = $this->createStub(ShopeeConnectionStore::class);
        $store->method('isConnected')->willReturnCallback(static fn (People $company): bool => in_array((int) $company->getId(), $connected, true));
        $service ??= $this->createStub(ShopeeService::class);
        $service->method('store')->willReturn($store);

        return new ShopeeMcpProvider(
            $entityManager,
            $roles,
            $service,
            $products ?? $this->createStub(ShopeeProductOperations::class),
            $orders ?? $this->createStub(ShopeeOrderOperations::class),
            $stockSync ?? $this->createStub(ShopeeStockSync::class),
        );
    }
}
