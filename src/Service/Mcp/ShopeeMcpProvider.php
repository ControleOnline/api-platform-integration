<?php

declare(strict_types=1);

namespace ControleOnline\Service\Mcp;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpShopeeProviderInterface;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\Shopee\ShopeeOrderOperations;
use ControleOnline\Service\Shopee\ShopeeProductOperations;
use ControleOnline\Service\Shopee\ShopeeStockSync;
use ControleOnline\Service\ShopeeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tenant-scoped MCP tools for Shopee. Every call re-checks that the authenticated
 * user can access the company and that the company has its own shop connection;
 * the company id sent by the client is never trusted as proof of authorization.
 */
final class ShopeeMcpProvider implements McpShopeeProviderInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly ShopeeService $shopeeService,
        private readonly ShopeeProductOperations $products,
        private readonly ShopeeOrderOperations $orders,
        private readonly ShopeeStockSync $stockSync,
    ) {
    }

    public function getStatus(int $companyId): array
    {
        return ['company_id' => $companyId, 'marketplace' => 'shopee']
            + $this->shopeeService->getConnectionStatus($this->resolveAccessibleCompany($companyId));
    }

    public function listItems(int $companyId, int $offset = 0, int $pageSize = 50, array $statuses = []): array
    {
        return $this->products->listItems($this->resolveConnectedCompany($companyId), $offset, $pageSize, $statuses);
    }

    public function getItem(int $companyId, int $itemId): array
    {
        return $this->products->getItem($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function listOrders(int $companyId, ?string $createdFrom = null, ?string $createdTo = null, ?string $cursor = null, int $pageSize = 50, ?string $status = null): array
    {
        return $this->orders->listOrders($this->resolveConnectedCompany($companyId), $createdFrom, $createdTo, $cursor, $pageSize, $status);
    }

    public function getOrder(int $companyId, string $orderSn): array
    {
        return $this->orders->getOrder($this->resolveConnectedCompany($companyId), $orderSn);
    }

    public function getTrackingNumber(int $companyId, string $orderSn, ?string $packageNumber = null): array
    {
        return $this->orders->getTrackingNumber($this->resolveConnectedCompany($companyId), $orderSn, $packageNumber);
    }

    public function importOrders(int $companyId, ?string $createdFrom = null, int $limit = 50): array
    {
        return $this->orders->importOrders($this->resolveConnectedCompany($companyId), $createdFrom, $limit);
    }

    public function updateStock(int $companyId, int $itemId, int $modelId, int $stock): array
    {
        return $this->products->updateStock($this->resolveConnectedCompany($companyId), $itemId, $modelId, $stock);
    }

    public function updatePrice(int $companyId, int $itemId, int $modelId, float $price): array
    {
        return $this->products->updatePrice($this->resolveConnectedCompany($companyId), $itemId, $modelId, $price);
    }

    public function updateItem(int $companyId, int $itemId, array $fields): array
    {
        return $this->products->updateItem($this->resolveConnectedCompany($companyId), $itemId, $fields);
    }

    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array
    {
        return $this->stockSync->syncStock($this->resolveConnectedCompany($companyId), $skus, $limit);
    }

    private function resolveConnectedCompany(int $companyId): People
    {
        $company = $this->resolveAccessibleCompany($companyId);
        if (!$this->shopeeService->store()->isConnected($company)) {
            throw new \InvalidArgumentException('Shopee is not connected for this company');
        }

        return $company;
    }

    private function resolveAccessibleCompany(int $companyId): People
    {
        foreach ($this->peopleRoleService->getAccessibleCompaniesForPeople() as $accessible) {
            if ($accessible instanceof People && (int) $accessible->getId() === $companyId) {
                $company = $this->entityManager->find(People::class, $companyId);
                if ($company instanceof People) {
                    return $company;
                }
            }
        }

        throw new \InvalidArgumentException('Company is not accessible to the current user');
    }
}
