<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;

/**
 * A marketplace that receives the ERP stock (api-platform-integration#613, #352). The ERP is the single source:
 * after any stock movement the broadcaster asks every channel to re-send the quantity of the affected products.
 */
interface MarketplaceStockChannelInterface
{
    /** Short stable key: "mercadolivre", "shopee", "amazon". */
    public function channelKey(): string;

    /**
     * Sends the ERP quantity (own warehouse, never Full) of these products. Must be a no-op ("skipped") when the
     * company has no connection with the channel or the stock master is not "erp".
     *
     * @param list<int> $productIds
     * @return array<string, mixed> at least ['success' => bool]; ['skipped' => reason] when nothing was sent
     */
    public function pushProducts(People $company, array $productIds): array;
}
