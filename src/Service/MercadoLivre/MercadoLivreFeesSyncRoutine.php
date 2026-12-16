<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Queues the download of the Mercado Livre fees once a day for each connected company
 * (api-platform-integration#251). The heavy work runs in the imports worker (job ml_fees_sync), so the screen
 * shows queued / processing / done. Schedule it in the "maintenance-routines" config (e.g. "20 4 * * *"): a
 * company refreshed less than 20 hours ago is skipped, so a more frequent cron is harmless.
 */
class MercadoLivreFeesSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_fees_sync';
    public const MIN_INTERVAL_SECONDS = 72000;

    public function __construct(private readonly MercadoLivreFeesService $feesService)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Taxas do Mercado Livre';
    }

    public function description(): string
    {
        return 'Baixa uma vez por dia as comissões, a tarifa fixa, o frete pago pelo vendedor e os custos do Full de cada conta '
            . 'do Mercado Livre, para o cálculo de preço e margem.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->feesService->listConnectedProviders() as $company) {
            $updated = strtotime((string) ($this->feesService->getFees($company)['updated_at'] ?? '')) ?: 0;
            if (time() - $updated < self::MIN_INTERVAL_SECONDS) {
                $summary[(string) $company->getId()] = ['skipped' => 'recent'];
                continue;
            }
            try {
                $job = $this->feesService->enqueue($company);
                $summary[(string) $company->getId()] = ['job' => $job['id'] ?? null, 'already_queued' => !empty($job['already_queued'])];
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
