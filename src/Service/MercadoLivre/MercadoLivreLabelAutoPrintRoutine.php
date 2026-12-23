<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/** Every few minutes prints the new Flex/agency shipping labels of each connected company (see MercadoLivreLabelAutoPrintService). */
class MercadoLivreLabelAutoPrintRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_label_auto_print';

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreLabelAutoPrintService $autoPrint,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Impressão automática das etiquetas de envio';
    }

    public function description(): string
    {
        return 'Imprime sozinha, na impressora do display com impressão automática ligada, a etiqueta de envio (Flex/agência) assim que o Mercado Livre libera, uma por envio e com corte.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $company) {
            try {
                $summary[(string) $company->getId()] = $this->autoPrint->run($company);
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
