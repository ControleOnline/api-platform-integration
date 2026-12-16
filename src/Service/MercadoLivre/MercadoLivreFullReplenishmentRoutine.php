<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Maintenance routine "mercadolivre_full_replenishment_sync" (api-platform-integration#167): reads the Full
 * replenishment suggestion of Mercado Livre (updated on Sundays) and pushes the price ranges of the stocks with
 * auto price on to the ML pricing automation. Enable it with a cron in "maintenance-routines" (e.g. daily 05:30,
 * before products_auto_manage).
 */
class MercadoLivreFullReplenishmentRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_full_replenishment_sync';

    public function __construct(
        private readonly MercadoLivreFullReplenishmentService $replenishment,
        private readonly MercadoLivrePricingAutomationService $pricing,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Mercado Livre: sugestão do Full e preço mín/máx';
    }

    public function description(): string
    {
        return 'Lê a sugestão de reposição do Full do Mercado Livre por produto e envia o preço mínimo/máximo '
            . 'calculado pelo ERP para a automação de preços dos anúncios (estoques com auto preço ligado).';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->replenishment->connectedProviders() as $provider) {
            $key = (string) $provider->getId();
            try {
                $summary[$key] = [
                    'full_replenishment' => $this->replenishment->sync($provider),
                    'pricing_automation' => $this->pricing->syncCompany($provider),
                ];
            } catch (\Throwable $exception) {
                $summary[$key] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
