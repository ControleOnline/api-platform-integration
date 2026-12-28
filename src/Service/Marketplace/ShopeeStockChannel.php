<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeStockSync;

/** Shopee as a stock channel: pushes the ERP source-warehouse quantity to the listings the publisher linked. */
class ShopeeStockChannel implements MarketplaceStockChannelInterface
{
    public function __construct(
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeStockSync $stockSync,
    ) {
    }

    public function channelKey(): string
    {
        return 'shopee';
    }

    public function isConnected(People $company): bool
    {
        return $this->store->isConnected($company);
    }

    public function pushProducts(People $company, array $productIds): array
    {
        return $this->stockSync->pushProducts($company, $productIds);
    }
}
