<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivreService;

/** ERP -> Mercado Livre leg of the shared stock (own warehouse only; Full is never overwritten). */
class MercadoLivreStockChannel implements MarketplaceStockChannelInterface
{
    public function __construct(private readonly MercadoLivreService $mercadoLivre)
    {
    }

    public function channelKey(): string
    {
        return 'mercadolivre';
    }

    public function pushProducts(People $company, array $productIds): array
    {
        return $this->mercadoLivre->pushStockForProducts($company, $productIds);
    }
}
