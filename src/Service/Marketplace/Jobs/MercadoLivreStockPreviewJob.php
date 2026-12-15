<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
use Doctrine\ORM\EntityManagerInterface;

/** Preview of the ML initial stock load, read only (api-platform-integration#175). */
class MercadoLivreStockPreviewJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_stock_preview';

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
        return $this->stockService->preview($company);
    }
}
