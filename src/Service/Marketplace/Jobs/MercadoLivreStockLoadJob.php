<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * ML initial stock load (api-platform-integration#175): snapshot, writes the ML quantities in the linked
 * warehouses and records the mark (date/time and who asked) for the sales stock moves.
 */
class MercadoLivreStockLoadJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_stock_load';

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly MercadoLivreStockService $stockService,
    ) {
        parent::__construct($entityManager);
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    protected function run(People $company, array $params, Import $import): array
    {
        return $this->stockService->apply($company, $import->getCreatedBy());
    }
}
