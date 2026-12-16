<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\RealtimeBatch;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Imports the ML orders of a period (default: the 12 months ML keeps in /orders/search) with the idempotent
 * importer, cancelled ones included (api-platform-integration#176). Works in 14-day windows and stops after a
 * time budget: the rest goes to a follow-up job that starts where this one stopped.
 */
class MercadoLivreOrdersBackfillJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ml_orders_backfill';
    private const WINDOW_DAYS = 14;
    private const TIME_BUDGET_SECONDS = 180;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly MercadoLivreService $mercadoLivreService,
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
        // Old orders: no manager push for them (the import runs inside RealtimeBatch, api-platform-integration#221).
        if (method_exists(RealtimeBatch::class, 'markHistorical')) {
            RealtimeBatch::markHistorical();
        }
        $from = new \DateTime((string) ($params['from'] ?? '-365 days'));
        $to = new \DateTime((string) ($params['to'] ?? 'now'));
        $deadline = time() + self::TIME_BUDGET_SECONDS;
        $stats = ['imported' => 0, 'updated' => 0, 'failed' => 0, 'seen' => 0];
        $windows = [];

        $cursor = clone $from;
        while ($cursor < $to && time() < $deadline) {
            $end = min((clone $cursor)->modify('+' . self::WINDOW_DAYS . ' days'), $to);
            $result = $this->mercadoLivreService->importOrdersBetween($company, $cursor, $end, $deadline);
            foreach ($stats as $key => $value) {
                $stats[$key] = $value + (int) ($result[$key] ?? 0);
            }
            $windows[] = ['from' => $cursor->format('Y-m-d'), 'to' => $end->format('Y-m-d'), 'total' => $result['total'] ?? null, 'seen' => $result['seen'] ?? 0];
            if (!empty($result['incomplete'])) {
                // Time ran out inside the window: the follow-up starts again at its beginning (idempotent).
                break;
            }
            $cursor = $end;
        }

        $next = null;
        if ($cursor < $to) {
            $next = $this->jobService->enqueue($company, self::TYPE, [
                'from' => $cursor->format(DATE_ATOM),
                'to' => $to->format(DATE_ATOM),
            ], $import->getCreatedBy(), true);
        }

        return ['success' => true, 'from' => $from->format(DATE_ATOM), 'to' => $to->format(DATE_ATOM), 'windows' => $windows, 'continues_in_job' => $next['id'] ?? null] + $stats;
    }
}
