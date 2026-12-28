<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A sales channel that receives the ERP stock (api-platform-integration#352). The ERP warehouse is the single source
 * of stock: when a sale on any channel moves it, MarketplaceStockPropagator pushes the new quantity to every other
 * channel. Mercado Livre and Shopee implement it; Amazon (and any new channel) only has to implement this and is picked
 * up automatically (autoconfigured tag "app.marketplace_stock_channel").
 */
#[AutoconfigureTag('app.marketplace_stock_channel')]
interface MarketplaceStockChannelInterface
{
    /** Same key as the channel integration, lowercase: "mercadolivre", "shopee", "amazon". */
    public function channelKey(): string;

    /** True when the company has this channel connected, so there is somewhere to send stock. */
    public function isConnected(People $company): bool;

    /**
     * Pushes the current ERP quantity of the products to the channel listings linked to them.
     *
     * @param list<int> $productIds
     * @return array<string, mixed> counts and failures; never throws for a single product
     */
    public function pushProducts(People $company, array $productIds): array;
}
