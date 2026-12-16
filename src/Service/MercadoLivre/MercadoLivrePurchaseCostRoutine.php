<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Daily import of the purchases made on Mercado Livre as real product cost (api-platform-integration#280). Optional
 * per company: config mercado-livre-purchases-cost = 1. Only high-confidence matches (catalog product or GTIN) are
 * applied; the rest is left for review in mercadolivre:purchases:cost --dry-run. Backup JSON in var/backups.
 */
class MercadoLivrePurchaseCostRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_purchases_cost';

    public function __construct(private readonly MercadoLivrePurchaseCostService $service)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Custo pelas compras no Mercado Livre';
    }

    public function description(): string
    {
        return 'Lê as compras feitas pela conta do Mercado Livre e grava o custo real dos produtos casados com segurança '
            . '(mesmo produto de catálogo ou GTIN). Ligue por empresa com a config mercado-livre-purchases-cost = 1.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->service->listConnectedProviders() as $company) {
            if (!$this->service->enabled($company)) {
                $summary[(string) $company->getId()] = ['skipped' => 'disabled'];
                continue;
            }
            try {
                $plan = $this->service->plan($company, 12);
                $result = $this->service->apply((int) $company->getId(), $plan['plan'], getcwd() . '/var/backups');
                $summary[(string) $company->getId()] = ['purchases' => $plan['purchases'], 'matched' => count($plan['matched']), 'review' => count($plan['review'])] + $result;
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
