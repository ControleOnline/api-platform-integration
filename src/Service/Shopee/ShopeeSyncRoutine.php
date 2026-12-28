<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Periodic Shopee cycle (api-platform-integration#352): imports and refreshes the orders of the last days (each one moves
 * the ERP stock once and pushes the new quantity to the other channels), then sends the ERP source-warehouse stock to the
 * shop, which also carries the sales made on Mercado Livre. Schedule it "* * * * *" in the "maintenance-routines" config of
 * the main company; it throttles itself to one run every 10 minutes per company and only runs for connected shops.
 */
class ShopeeSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'shopee_sync';
    public const MIN_INTERVAL_SECONDS = 600;
    private const LOOKBACK = '-3 days';

    public function __construct(
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeOrderOperations $orders,
        private readonly ShopeeStockSync $stockSync,
        private readonly ShopeeStockPolicy $policy,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Sincronizar pedidos e estoque da Shopee';
    }

    public function description(): string
    {
        return 'Importa os pedidos dos últimos 3 dias e atualiza o status (baixa o estoque do galpão uma vez e devolve no cancelamento), '
            . 'depois envia o estoque do galpão do ERP à loja Shopee. Nunca usa o estoque do Full.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->store->connectedCompanies() as $company) {
            $id = (string) $company->getId();
            $last = strtotime((string) ($this->store->state($company)['last_sync_at'] ?? '')) ?: 0;
            if (time() - $last < self::MIN_INTERVAL_SECONDS) {
                $summary[$id] = ['skipped' => 'recent', 'last' => date('Y-m-d H:i:s', $last)];
                continue;
            }
            try {
                $orders = $this->orders->importOrders($company, date(DATE_ATOM, strtotime(self::LOOKBACK)), 100);
                // ERP -> Shopee stock only after the company makes the ERP the stock master (same switch as ML and Amazon).
                $stock = $this->policy->isErpMaster($company) ? $this->stockSync->syncStock($company) : ['skipped' => 'stock_master_is_marketplace'];
                $summary[$id] = [
                    'orders' => ['imported' => $orders['imported'] ?? 0, 'updated' => $orders['updated'] ?? 0, 'failed' => $orders['failed'] ?? 0, 'error' => $orders['error'] ?? null],
                    'stock' => ['updated' => $stock['updated'] ?? 0, 'unmatched' => count($stock['unmatched_skus'] ?? []), 'skipped' => $stock['skipped'] ?? null, 'error' => $stock['error'] ?? null],
                ];
            } catch (\Throwable $exception) {
                $summary[$id] = ['success' => false, 'error' => $exception::class];
            }
            $this->store->storeState($company, ['last_sync_at' => date('Y-m-d H:i:s')]);
        }

        return $summary;
    }
}
