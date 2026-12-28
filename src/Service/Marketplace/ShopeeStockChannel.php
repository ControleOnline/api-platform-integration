<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpStockSource;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeStockSync;

/**
 * ERP -> Shopee leg of the shared stock. Thin adapter over ShopeeStockSync (api-platform-integration#352): the
 * Shopee sub-task owns that class and can replace this adapter once its own warehouse source is in place.
 */
class ShopeeStockChannel implements MarketplaceStockChannelInterface
{
    public function __construct(
        private readonly ShopeeStockSync $stockSync,
        private readonly ShopeeConnectionStore $store,
        private readonly AmazonSpStockSource $stockSource,
    ) {
    }

    public function channelKey(): string
    {
        return 'shopee';
    }

    public function pushProducts(People $company, array $productIds): array
    {
        if (!$this->stockSource->isErpMaster($company)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        if (!$this->store->isConnected($company)) {
            return ['success' => true, 'skipped' => 'not_connected'];
        }
        // The SKUs come from the same own-warehouse query used for Amazon, so Full is never summed.
        $skus = array_keys($this->stockSource->quantities($company, [], 2000, $productIds));
        if ($skus === []) {
            return ['success' => true, 'skipped' => 'no_products'];
        }

        return $this->stockSync->syncStock($company, $skus, count($skus));
    }
}
