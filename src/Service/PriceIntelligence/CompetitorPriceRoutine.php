<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;
use ControleOnline\Service\MaintenanceRoutineInterface;

/** Periodic collection of competitor prices for the supplier items (api-platform-integration#604). Only reads. */
class CompetitorPriceRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'competitor_prices';
    private const SECONDS_PER_COMPANY = 120;

    public function __construct(private readonly PriceIntelligenceService $service)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Preços da concorrência';
    }

    public function description(): string
    {
        return 'Lê no Mercado Livre os preços dos produtos cotados com fornecedores, para as empresas com a inteligência '
            . 'de preços ligada (config price-intelligence). Só lê.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->service->companiesWith(IntelligenceSettings::CONFIG) as $company) {
            try {
                if (!$this->service->settings($company)['enabled']) {
                    continue;
                }
                $summary[(string) $company->getId()] = $this->service->collectCompetitorPrices($company, false, time() + self::SECONDS_PER_COMPANY);
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
