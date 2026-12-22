<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Reads the competition (price to win) of the linked Mercado Livre listings of each connected company
 * (api-platform-integration#413). Schedule it in the "maintenance-routines" config (e.g. every hour, "5 * * * *"):
 * each run reads the listings with the oldest reading first, so a large catalog is covered over a few runs.
 * It only reads: no price is changed.
 */
class MercadoLivreCompetitionRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_competition_sync';
    private const LIMIT_PER_COMPANY = 150;
    private const SECONDS_PER_COMPANY = 120;

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreCompetitionService $competition,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Concorrência do Mercado Livre';
    }

    public function description(): string
    {
        return 'Lê o preço para ganhar dos anúncios de catálogo de cada conta do Mercado Livre e guarda se o anúncio está '
            . 'ganhando, empatando ou perdendo para a concorrência. Só lê: não altera preço.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $company) {
            try {
                $result = $this->competition->syncCompany($company, self::LIMIT_PER_COMPANY, time() + self::SECONDS_PER_COMPANY);
                $summary[(string) $company->getId()] = [
                    'read' => $result['read'],
                    'failed' => $result['failed'],
                    'started_losing' => count($result['started_losing']),
                    'stopped' => $result['stopped'],
                ];
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
