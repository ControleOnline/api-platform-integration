<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Maintenance routine "mercadolivre_full_replenishment_sync" (api-platform-integration#167): reads the Full
 * replenishment suggestion of Mercado Livre (updated on Sundays). Enable it with a cron in "maintenance-routines"
 * (e.g. daily 05:30, before products_auto_manage). It no longer touches prices (api-platform-integration#664): the
 * daily push of every price range raised listings lowered on purpose (Full burn) back to the old floor. Prices are
 * only changed by the single price routine, per affected stock (MercadoLivrePricingQueueRoutine).
 */
class MercadoLivreFullReplenishmentRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_full_replenishment_sync';

    public function __construct(
        private readonly MercadoLivreFullReplenishmentService $replenishment,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Mercado Livre: sugestão do Full';
    }

    public function description(): string
    {
        return 'Lê a sugestão de reposição do Full do Mercado Livre por produto. Não altera preço: o preço é aplicado '
            . 'só pela fila de preço (mercadolivre_pricing_queue), por produto afetado.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->replenishment->connectedProviders() as $provider) {
            $key = (string) $provider->getId();
            try {
                $summary[$key] = ['full_replenishment' => $this->replenishment->sync($provider)];
            } catch (\Throwable $exception) {
                $summary[$key] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
