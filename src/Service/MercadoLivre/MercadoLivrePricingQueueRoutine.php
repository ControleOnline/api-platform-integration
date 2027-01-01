<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MaintenanceRoutineInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Worker of the single Mercado Livre price routine (api-platform-integration#664): whenever the Firebase processing
 * queue has stocks, applies the price of only those stocks on Mercado Livre (ERP range -> pricing automation, or
 * raise up to the minimum when the listing has no automation) and removes them from the queue. This is the only
 * routine that changes prices on Mercado Livre: no daily sync runs over every product anymore. Schedule it in
 * "maintenance-routines" every minute ("* * * * *"); an empty queue costs one read.
 */
class MercadoLivrePricingQueueRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_pricing_queue';
    /** Stocks per company per run; the rest stays queued for the next run. */
    private const LIMIT_PER_COMPANY = 100;

    public function __construct(
        private readonly MercadoLivrePricingQueue $queue,
        private readonly MercadoLivrePricingAutomationService $pricing,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Mercado Livre: fila de preço';
    }

    public function description(): string
    {
        return 'Aplica no Mercado Livre o preço só dos produtos que entraram na fila de processamento (preço, custo ou '
            . 'regra alterados no ERP). Única rotina que altera preço no Mercado Livre; não varre todos os produtos.';
    }

    public function run(): array
    {
        $summary = [];
        if (!$this->queue->isAvailable()) {
            return ['skipped_reason' => 'firebase_not_configured'];
        }
        foreach ($this->queue->pending() as $companyId => $ids) {
            $batch = array_slice($ids, 0, self::LIMIT_PER_COMPANY);
            try {
                $company = $this->entityManager->getRepository(People::class)->find($companyId);
                $result = $company instanceof People
                    ? $this->pricing->syncCompany($company, $batch, count($batch))
                    : ['skipped_reason' => 'company_not_found'];
                unset($result['results']);
                $summary[(string) $companyId] = ['queued' => count($ids), 'processed' => count($batch)] + $result;
            } catch (\Throwable $exception) {
                $summary[(string) $companyId] = ['queued' => count($ids), 'processed' => 0, 'error' => $exception->getMessage()];
            } finally {
                // Acked also when the batch failed (#664 QA): a failing batch is never retried every minute forever.
                // The outcome of each stock is kept in the product extra data (pricing_automation_*) and the next
                // trigger (ERP range change) queues the stock again.
                try {
                    $this->queue->ack($companyId, $batch);
                } catch (\Throwable $exception) {
                    $summary[(string) $companyId]['ack_error'] = $exception->getMessage();
                }
            }
        }

        return $summary;
    }
}
