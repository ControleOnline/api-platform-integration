<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use ControleOnline\Service\Marketplace\Jobs\MercadoLivreLabelCacheJob;
use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Queues the label cache job (ml_label_cache) of every company with Mercado Livre connected and the cache
 * on, so the labels of the day are local before the panel opens. A job still queued is not repeated.
 */
class MercadoLivreLabelCacheRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_label_cache';

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreLabelCacheService $labelCache,
        private readonly MarketplaceJobService $jobService,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Cache de etiquetas do Mercado Livre';
    }

    public function description(): string
    {
        return 'Baixa as etiquetas (PDF e, se configurado, ZPL) dos envios prontos para imprimir e guarda no sistema, '
            . 'para o painel e a impressão em lote não esperarem o Mercado Livre.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $company) {
            if (!$this->labelCache->isEnabled($company)) {
                $summary[(string) $company->getId()] = ['skipped' => 'disabled'];
                continue;
            }
            try {
                $job = $this->jobService->enqueue($company, MercadoLivreLabelCacheJob::TYPE);
                $summary[(string) $company->getId()] = ['job' => $job['id'] ?? null, 'already_queued' => !empty($job['already_queued'])];
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
