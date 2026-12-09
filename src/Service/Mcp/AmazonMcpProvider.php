<?php

declare(strict_types=1);

namespace ControleOnline\Service\Mcp;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpFeedOperations;
use ControleOnline\Service\Amazon\AmazonSpListingOperations;
use ControleOnline\Service\Amazon\AmazonSpOrderOperations;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\McpAmazonProviderInterface;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tenant-scoped MCP tools for Amazon SP-API. Every call re-checks that the
 * authenticated user can access the company and that the company has its own
 * seller connection; tokens never leave AmazonSpService.
 */
final class AmazonMcpProvider implements McpAmazonProviderInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly AmazonSpService $amazonSpService,
        private readonly AmazonSpOrderOperations $orders,
        private readonly AmazonSpListingOperations $listings,
        private readonly AmazonSpFeedOperations $feeds,
    ) {
    }

    public function getStatus(int $companyId): array
    {
        return ['company_id' => $companyId, 'marketplace' => 'amazon']
            + $this->amazonSpService->getConnectionStatus($this->resolveAccessibleCompany($companyId));
    }

    public function listOrders(int $companyId, ?string $createdAfter = null, ?string $nextToken = null, int $limit = 50, array $statuses = []): array
    {
        return $this->orders->listOrders($this->resolveConnectedCompany($companyId), $createdAfter, $nextToken, $limit, $statuses);
    }

    public function getOrder(int $companyId, string $orderId): array
    {
        return $this->orders->getOrder($this->resolveConnectedCompany($companyId), $orderId);
    }

    public function importOrders(int $companyId, ?string $createdAfter = null, int $limit = 20): array
    {
        return $this->orders->importOrders($this->resolveConnectedCompany($companyId), $createdAfter, $limit);
    }

    public function searchListings(int $companyId, ?string $pageToken = null, int $pageSize = 20): array
    {
        return $this->listings->searchListings($this->resolveConnectedCompany($companyId), $pageToken, $pageSize);
    }

    public function getListing(int $companyId, string $sku): array
    {
        return $this->listings->getListing($this->resolveConnectedCompany($companyId), $sku);
    }

    public function searchCatalog(int $companyId, string $keywords): array
    {
        return $this->listings->searchCatalog($this->resolveConnectedCompany($companyId), $keywords);
    }

    public function getInventory(int $companyId, array $skus = [], ?string $nextToken = null): array
    {
        return $this->listings->getInventorySummaries($this->resolveConnectedCompany($companyId), $skus, $nextToken);
    }

    public function updateListingQuantity(int $companyId, string $sku, int $quantity): array
    {
        return $this->listings->updateQuantity($this->resolveConnectedCompany($companyId), $sku, $quantity);
    }

    public function updateListingPrice(int $companyId, string $sku, float $amount, string $currency = 'BRL'): array
    {
        return $this->listings->updatePrice($this->resolveConnectedCompany($companyId), $sku, $amount, $currency);
    }

    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array
    {
        return $this->feeds->syncStock($this->resolveConnectedCompany($companyId), $skus, $limit);
    }

    public function getFeed(int $companyId, string $feedId): array
    {
        return $this->feeds->getFeed($this->resolveConnectedCompany($companyId), $feedId);
    }

    private function resolveConnectedCompany(int $companyId): People
    {
        $company = $this->resolveAccessibleCompany($companyId);
        if (!$this->amazonSpService->store()->isConnected($company)) {
            throw new \InvalidArgumentException('Amazon is not connected for this company');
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
