<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Maintenance routine "products_ncm_propagate" (api-platform-integration#611): an NCM change in the ERP goes on its
 * own to every channel where the product is published (owner request, 28/12). It sends only what is approved:
 * the ERP NCM (NF-e, Mercado Livre with no divergence, or approved by the operator in products:ncm:review);
 * products still on the review list are skipped. Off by default: enable it with a cron in "maintenance-routines"
 * (e.g. hourly) after checking one SKU with products:ncm:propagate --apply.
 */
class ProductNcmPropagationRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'products_ncm_propagate';

    public function __construct(
        private readonly ProductNcmPropagationService $propagation,
        private readonly MercadoLivreService $mercadoLivre,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'NCM dos produtos: enviar aos canais';
    }

    public function description(): string
    {
        return 'Envia o NCM do ERP aos canais onde o produto está publicado (Mercado Livre e os próximos) quando o '
            . 'do canal estiver diferente. Produtos em revisão de NCM não são enviados.';
    }

    public function run(): array
    {
        $summary = [];
        // Mercado Livre is the only NcmChannelInterface today; its connected companies are the ones with listings.
        foreach ($this->mercadoLivre->listConnectedProviders() as $company) {
            try {
                $summary[(string) $company->getId()] = $this->propagation->propagate($company, null, true)['channels'];
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
