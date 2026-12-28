<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Service\MaintenanceRoutineInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Periodic Amazon reconciliation (api-platform-integration#613): imports the last days of orders, takes the sold
 * stock out of the own warehouse, puts it back on cancellations and re-sends the quantity to the channels.
 * Schedule "* * * * *" in "maintenance-routines": it throttles itself to one run every 10 minutes per company.
 */
class AmazonOrdersSyncRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'amazon_orders_sync';
    public const MIN_INTERVAL_SECONDS = 600;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmazonSpConnectionStore $store,
        private readonly AmazonSpOrderOperations $orders,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Sincronizar pedidos da Amazon';
    }

    public function description(): string
    {
        return 'Importa os pedidos recentes da Amazon, baixa o estoque do galpão (e estorna cancelamentos) e reenvia a '
            . 'quantidade aos canais quando o estoque mestre é o ERP.';
    }

    public function run(): array
    {
        $summary = [];
        $companies = [];
        foreach ($this->entityManager->getRepository(Config::class)->findBy(['configKey' => AmazonSpConnectionStore::SELLER_ID]) as $config) {
            $company = $config instanceof Config ? $config->getPeople() : null;
            if ($company instanceof People && $this->store->isConnected($company)) {
                $companies[(int) $company->getId()] = $company;
            }
        }
        foreach ($companies as $id => $company) {
            $last = strtotime((string) ($this->store->state($company)['last_orders_import_at'] ?? '')) ?: 0;
            if (time() - $last < self::MIN_INTERVAL_SECONDS) {
                $summary[(string) $id] = ['skipped' => 'recent'];
                continue;
            }
            try {
                $result = $this->orders->importOrders($company, '-3 days', 50);
                $summary[(string) $id] = array_intersect_key($result, array_flip(['success', 'imported', 'skipped', 'failed', 'stock_moved_products', 'stock_push']));
            } catch (\Throwable $exception) {
                $summary[(string) $id] = ['success' => false, 'error' => $exception::class];
            }
        }

        return $summary;
    }
}
