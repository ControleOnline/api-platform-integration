<?php

namespace ControleOnline\Service\ComprasParaguai;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Service\MaintenanceRoutineInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Periodic refresh of the Compras Paraguai quotes (api-platform-integration#576). Schedule it daily in
 * "maintenance-routines"; each company runs only when its own interval_days (config comprasparaguai-quotes) elapsed.
 */
class ComprasParaguaiQuoteRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'comprasparaguai_quotes';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ComprasParaguaiQuoteService $service,
        private readonly ComprasParaguaiSettings $settings,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Cotações do Compras Paraguai';
    }

    public function description(): string
    {
        return 'Atualiza os preços dos orçamentos (entrega no Brasil / não entrega) de cada categoria do Compras Paraguai, '
            . 'no intervalo configurado por empresa (config comprasparaguai-quotes).';
    }

    public function run(): array
    {
        $summary = [];
        $companies = [];
        foreach ($this->entityManager->getRepository(Config::class)->findBy(['configKey' => ComprasParaguaiSettings::CONFIG]) as $config) {
            $company = $config instanceof Config ? $config->getPeople() : null;
            if ($company instanceof People) {
                $companies[(int) $company->getId()] = $company;
            }
        }
        foreach ($companies as $id => $company) {
            try {
                $settings = $this->settings->get($company);
                if (!$this->service->isDue($id, $settings)) {
                    $summary[(string) $id] = ['skipped' => 'not due or disabled'];
                    continue;
                }
                $result = $this->service->sync($id, $settings, false);
                $summary[(string) $id] = ['categories' => count($result['categories'])];
            } catch (\Throwable $exception) {
                $summary[(string) $id] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
