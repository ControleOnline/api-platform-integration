<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\SupplierAutomation\SupplierAutomationRules;

/** Periodic reading of the supplier WhatsApp catalogs (api-platform-integration#577); schedule it daily. */
class WhatsAppCatalogRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'whatsapp_catalog_quotes';

    public function __construct(private readonly PriceIntelligenceService $service)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Catálogos de WhatsApp dos fornecedores';
    }

    public function description(): string
    {
        return 'Atualiza o orçamento de cada fornecedor com WhatsApp ligado, a partir do catálogo dele. Não envia mensagem.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->service->companiesWith(SupplierAutomationRules::CONFIG) as $company) {
            try {
                $result = $this->service->syncWhatsAppCatalogs($company, false);
                if ($result !== []) {
                    $summary[(string) $company->getId()] = $result;
                }
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
