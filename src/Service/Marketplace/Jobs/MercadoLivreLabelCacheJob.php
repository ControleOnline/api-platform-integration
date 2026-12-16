<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreLabelCacheService;
use ControleOnline\Service\MercadoLivre\MercadoLivreShippingService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Downloads the labels of the shipments ready to print into the local cache (shipping_label_cache) and
 * drops the ones that left. Queued by the routine mercadolivre_label_cache.
 */
class MercadoLivreLabelCacheJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_label_cache';
    private const TIME_BUDGET_SECONDS = 240;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreShippingService $shippingService,
        private readonly MercadoLivreLabelCacheService $labelCache,
    ) {
        parent::__construct($entityManager);
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    protected function run(People $company, array $params, Import $import): array
    {
        return $this->mercadoLivreService->runAsProviderAdmin($company, function () use ($company): array {
            $deadline = time() + self::TIME_BUDGET_SECONDS;
            $printable = $this->shippingService->listPendingShipments($company, true);

            return ['success' => true] + $this->labelCache->refresh($company, $printable, $deadline);
        });
    }
}
