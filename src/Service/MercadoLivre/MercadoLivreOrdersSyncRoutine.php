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

    /** ERP -> ML stock (#143) runs at most every 30 minutes, and only where "marketplace-stock-master" is "erp". */
    public const STOCK_INTERVAL_SECONDS = 1800;

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly ?MercadoLivreInvoiceService $invoiceService = null,
        private readonly ?MercadoLivreStockService $stockService = null,
    ) {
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
            . 'cancelamento) dos pedidos ainda em aberto, para não depender só do webhook. Se o estoque mestre for o ERP, '
            . 'envia o estoque do galpão aos anúncios (pausa sem estoque, reativa quando volta). De hora em hora, o '
            . 'estoque do Full no ERP segue o disponível do Full no Mercado Livre.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $provider) {
            $id = (string) $provider->getId();
            $state = $this->mercadoLivreService->getStoredIntegrationState($provider);
            $last = strtotime((string) ($state['last_orders_reconcile_at'] ?? '')) ?: 0;
            if (time() - $last < self::MIN_INTERVAL_SECONDS) {
                $summary[$id] = ['skipped' => 'recent', 'last' => date('Y-m-d H:i:s', $last)];
            } else {
                try {
                    $summary[$id] = $this->mercadoLivreService->reconcileOrders($provider);
                } catch (\Throwable $exception) {
                    $summary[$id] = ['success' => false, 'error' => $exception->getMessage()];
                }
            }

            // Automatic NF-e (#148): shipments still waiting for the invoice, retries and uploads (only where enabled).
            if (!isset($summary[$id]['skipped']) && $this->invoiceService?->isEnabled($provider)) {
                try {
                    $nfe = $this->invoiceService->processPending($provider);
                } catch (\Throwable $exception) {
                    $nfe = ['error' => $exception->getMessage()];
                }
                $summary[$id] = ['orders' => $summary[$id], 'nfe' => ['processed' => $nfe['processed'] ?? 0, 'error' => $nfe['error'] ?? null]];
            }

            $lastStock = strtotime((string) ($state['last_stock_sync_at'] ?? '')) ?: 0;
            if (time() - $lastStock >= self::STOCK_INTERVAL_SECONDS) {
                try {
                    $stock = $this->mercadoLivreService->syncStockToMarketplace($provider);
                } catch (\Throwable $exception) {
                    $stock = ['success' => false, 'error' => $exception->getMessage()];
                }
                if (($stock['skipped'] ?? null) !== 'stock_master_is_marketplace') {
                    $summary[$id] = ['orders' => $summary[$id], 'stock' => $stock];
                }
            }

            // The Full warehouse follows Mercado Livre once an hour (api-platform-integration#694).
            try {
                $full = $this->stockService?->reconcileFulfillmentIfDue($provider);
            } catch (\Throwable $exception) {
                $full = ['success' => false, 'error' => $exception->getMessage()];
            }
            if ($full !== null) {
                $summary[$id] = ['orders' => $summary[$id], 'full_stock' => ['success' => $full['success'] ?? false, 'error' => $full['error'] ?? null, 'changed' => count($full['changes'] ?? [])]];
            }
        }

        return $summary;
    }
}
