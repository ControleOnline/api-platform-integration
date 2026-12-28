<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeStockPolicy;
use ControleOnline\Service\Shopee\ShopeeStockSync;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * ERP -> Shopee leg of the shared stock (api-platform-integration#352). Sends the source-warehouse quantity (never
 * Full) of the products: straight to the listing the publisher linked, and by SKU for the ones that are not linked.
 * Only while "marketplace-stock-master" is "erp" and the shop is connected.
 */
class ShopeeStockChannel implements MarketplaceStockChannelInterface
{
    public function __construct(
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeStockSync $stockSync,
        private readonly ShopeeStockPolicy $policy,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function channelKey(): string
    {
        return 'shopee';
    }

    public function pushProducts(People $company, array $productIds): array
    {
        if (!$this->policy->isErpMaster($company)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        if (!$this->store->isConnected($company)) {
            return ['success' => true, 'skipped' => 'not_connected'];
        }
        $result = $this->stockSync->pushProducts($company, $productIds);
        if ($result['unlinked'] !== []) {
            $skus = $this->entityManager->getConnection()->fetchFirstColumn(
                "SELECT sku FROM product WHERE id IN (:ids) AND company_id = :company AND sku <> ''",
                ['ids' => $result['unlinked'], 'company' => (int) $company->getId()],
                ['ids' => ArrayParameterType::INTEGER]
            );
            if ($skus !== []) {
                $bySku = $this->stockSync->syncStock($company, array_map('strval', $skus), count($skus));
                $result['by_sku'] = ['updated' => $bySku['updated'] ?? 0, 'unmatched' => count($bySku['unmatched_skus'] ?? []), 'error' => $bySku['error'] ?? null];
                $result['success'] = $result['success'] && !empty($bySku['success']);
            }
        }

        return $result;
    }
}
