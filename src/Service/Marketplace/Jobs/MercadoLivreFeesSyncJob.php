<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreFeesService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Downloads the Mercado Livre fees of the company in the queue (api-platform-integration#251): commissions by
 * category and listing type, fixed fee bands, seller paid shipping, Full billing and the observed effective rate.
 * Queued by the daily routine mercadolivre_fees_sync or by "Atualizar agora" on the integration screen.
 */
class MercadoLivreFeesSyncJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_fees_sync';
    private const TIME_BUDGET_SECONDS = 300;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly MercadoLivreFeesService $feesService,
    ) {
        parent::__construct($entityManager);
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    protected function run(People $company, array $params, Import $import): array
    {
        return $this->feesService->runAsProviderAdmin($company, function () use ($company): array {
            $result = $this->feesService->sync($company, time() + self::TIME_BUDGET_SECONDS);
            if (!empty($result['success'])) {
                $this->feesService->storeRoutineState($company, ['last_sync_at' => date('Y-m-d H:i:s')]);
            }

            return $result;
        });
    }
}
