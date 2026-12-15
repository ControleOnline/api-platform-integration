<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderFinanceService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Books the financial entries of the ML sales in the queue (api-platform-integration#173, #183).
 * Params: all (every ML sale, not only new/changed), since (Y-m-d), billing (monthly billing periods, first job
 * only), after_id (continuation). Stops after a time budget and queues a follow-up from the next order.
 */
class MercadoLivreFinanceSyncJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_finance_sync';
    private const TIME_BUDGET_SECONDS = 180;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly MercadoLivreOrderFinanceService $financeService,
        private readonly MarketplaceJobService $jobService,
    ) {
        parent::__construct($entityManager);
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    protected function run(People $company, array $params, Import $import): array
    {
        return $this->financeService->runAsProviderAdmin($company, function () use ($company, $params, $import): array {
            $deadline = time() + self::TIME_BUDGET_SECONDS;
            $afterId = (int) ($params['after_id'] ?? 0);
            $ids = $this->financeService->findOrdersToSync($company, !empty($params['all']), ($params['since'] ?? null) ?: null);
            sort($ids);
            $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > $afterId));

            $stats = ['orders' => 0, 'failed' => 0, 'divergent' => 0, 'by_category' => []];
            $errors = [];
            $lastId = $afterId;
            foreach ($ids as $id) {
                if (time() >= $deadline) {
                    break;
                }
                $lastId = $id;
                $order = $this->financeService->findOrder($id);
                if (!$order instanceof Order) {
                    continue;
                }
                try {
                    $result = $this->financeService->syncOrder($order);
                } catch (\Throwable $exception) {
                    $result = ['error' => $exception->getMessage()];
                }
                if (isset($result['error'])) {
                    $stats['failed']++;
                    $errors[] = ['order_id' => $id, 'error' => $result['error']];
                    continue;
                }
                $stats['orders']++;
                foreach ((array) ($result['entries'] ?? []) as $entry) {
                    $sign = $entry['kind'] === 'receivable' ? 1 : -1;
                    $stats['by_category'][$entry['category']] = round(($stats['by_category'][$entry['category']] ?? 0) + $sign * $entry['amount'], 2);
                }
                foreach ((array) ($result['reconciliation'] ?? []) as $row) {
                    if (abs((float) ($row['difference'] ?? 0)) > 0.01) {
                        $stats['divergent']++;
                    }
                }
            }

            $billing = null;
            if ((int) ($params['billing'] ?? 0) > 0 && $afterId === 0) {
                $billing = $this->financeService->syncBilling($company, (int) $params['billing']);
            }

            $remaining = count(array_filter($ids, static fn (int $id): bool => $id > $lastId));
            $next = null;
            if ($remaining > 0) {
                $next = $this->jobService->enqueue($company, self::TYPE, ['all' => !empty($params['all']), 'since' => $params['since'] ?? null, 'after_id' => $lastId], $import->getCreatedBy(), true);
            }

            return ['success' => true, 'remaining' => $remaining, 'continues_in_job' => $next['id'] ?? null, 'errors' => array_slice($errors, 0, 20), 'billing' => $billing] + $stats;
        });
    }
}
