<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Daily safety cleanup of the label cache: labels of shipments that left, labels older than the retention
 * (config mercadolivre-label-cache-days, default 15) and files of the context lost by the index.
 */
class MercadoLivreLabelCacheCleanupRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_label_cache_cleanup';

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreLabelCacheService $labelCache,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Limpeza do cache de etiquetas do Mercado Livre';
    }

    public function description(): string
    {
        return 'Apaga as etiquetas guardadas de envios já despachados, entregues ou cancelados e as mais antigas que o prazo configurado.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $company) {
            try {
                $summary[(string) $company->getId()] = ['removed' => $this->labelCache->cleanup($company, true)];
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
