<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Keeps the financial entries of Mercado Livre sales up to date (ControleOnline/api-platform-integration#173):
 * books new orders, rebooks orders changed by the import (status, refund, return) and flips sales to paid when
 * Mercado Pago releases the money. Once a day it also books the monthly billing charges (Product Ads, Full,
 * advance of money). Schedule it "* * * * *" in the "maintenance-routines" config: it throttles itself.
 */
class MercadoLivreFinanceSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_finance_sync';
    public const MIN_INTERVAL_SECONDS = 900;
    public const BILLING_INTERVAL_SECONDS = 86400;
    public const ORDERS_PER_RUN = 60;

    public function __construct(private readonly MercadoLivreOrderFinanceService $financeService)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Financeiro das vendas do Mercado Livre';
    }

    public function description(): string
    {
        return 'Lança no financeiro a receita, as tarifas, o frete, os impostos e os estornos de cada venda do Mercado Livre '
            . 'e, uma vez por dia, as cobranças da fatura (publicidade, Full, antecipação).';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->financeService->listConnectedProviders() as $provider) {
            $state = $this->financeService->getRoutineState($provider);
            $last = strtotime((string) ($state['last_orders_at'] ?? '')) ?: 0;
            if (time() - $last < self::MIN_INTERVAL_SECONDS) {
                $summary[(string) $provider->getId()] = ['skipped' => 'recent'];
                continue;
            }

            $summary[(string) $provider->getId()] = $this->financeService->runAsProviderAdmin($provider, function () use ($provider, $state): array {
                $result = ['orders' => 0, 'failed' => 0, 'divergent' => 0];
                foreach ($this->financeService->findOrdersToSync($provider, false, null, self::ORDERS_PER_RUN) as $orderId) {
                    try {
                        $order = $this->financeService->findOrder($orderId);
                        if (!$order instanceof Order) {
                            continue;
                        }
                        $row = $this->financeService->syncOrder($order);
                        isset($row['error']) ? $result['failed']++ : $result['orders']++;
                        foreach ((array) ($row['reconciliation'] ?? []) as $reconciliation) {
                            if (abs((float) ($reconciliation['difference'] ?? 0)) > 0.01) {
                                $result['divergent']++;
                            }
                        }
                    } catch (\Throwable $exception) {
                        $result['failed']++;
                        $result['last_error'] = $exception->getMessage();
                    }
                }
                $patch = ['last_orders_at' => date('Y-m-d H:i:s')];

                $lastBilling = strtotime((string) ($state['last_billing_at'] ?? '')) ?: 0;
                if (time() - $lastBilling >= self::BILLING_INTERVAL_SECONDS) {
                    try {
                        $billing = $this->financeService->syncBilling($provider, 2, null, time() + 150);
                        $result['billing'] = !empty($billing['success']) ? array_keys($billing['periods'] ?? []) : $billing;
                        $patch['last_billing_at'] = date('Y-m-d H:i:s');
                    } catch (\Throwable $exception) {
                        $result['billing_error'] = $exception->getMessage();
                    }
                }
                $this->financeService->storeRoutineState($provider, $patch);

                return $result;
            });
        }

        return $summary;
    }
}
