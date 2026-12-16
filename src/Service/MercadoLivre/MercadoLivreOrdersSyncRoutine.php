<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;

/**
 * Periodic reconciliation of Mercado Livre orders, so the ERP does not depend only on the webhook
 * (ControleOnline/api-platform-integration#158). Imports and refreshes the orders of the last days and the older
 * ones still open. Enabled and scheduled in the "maintenance-routines" config of the main company
 * ("* * * * *": it throttles itself to one run every 10 minutes per company), run per tenant by app:maintenance:run.
 */
class MercadoLivreOrdersSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_orders_sync';

    /**
     * app:cron:run walks the tenants one after another, so a tenant's maintenance cycle rarely starts on the exact
     * minute of an "every 15 minutes" expression. Schedule the routine "* * * * *" and let it throttle itself per company.
     */
    public const MIN_INTERVAL_SECONDS = 600;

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
            $last = strtotime((string) ($this->mercadoLivreService->getStoredIntegrationState($provider)['last_orders_reconcile_at'] ?? '')) ?: 0;
            if (time() - $last < self::MIN_INTERVAL_SECONDS) {
                $summary[(string) $provider->getId()] = ['skipped' => 'recent', 'last' => date('Y-m-d H:i:s', $last)];
                continue;
            }
            try {
                $summary[(string) $provider->getId()] = $this->mercadoLivreService->reconcileOrders($provider);
            } catch (\Throwable $exception) {
                $summary[(string) $provider->getId()] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
