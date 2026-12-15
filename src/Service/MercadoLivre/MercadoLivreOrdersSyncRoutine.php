<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Periodic reconciliation of Mercado Livre orders, so the ERP does not depend only on the webhook
 * (ControleOnline/api-platform-integration#158). Imports and refreshes the orders of the last days and the older
 * ones still open. Enabled and scheduled in the "maintenance-routines" config of the main company
 * (e.g. every 15 minutes), run per tenant by app:maintenance:run.
 */
class MercadoLivreOrdersSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_orders_sync';

    public function __construct(private readonly MercadoLivreService $mercadoLivreService)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Sincronizar pedidos do Mercado Livre';
    }

    public function description(): string
    {
        return 'Importa os pedidos dos últimos 3 dias e atualiza o status (pagamento, envio, Full, entrega, devolução, '
            . 'cancelamento) dos pedidos ainda em aberto, para não depender só do webhook.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $provider) {
            try {
                $summary[(string) $provider->getId()] = $this->mercadoLivreService->reconcileOrders($provider);
            } catch (\Throwable $exception) {
                $summary[(string) $provider->getId()] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
