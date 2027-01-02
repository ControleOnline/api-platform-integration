<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Burn deadline trigger of the single Mercado Livre price routine (api-platform-integration#767). It never changes a
 * price: for the Full stocks with auto price on, it keeps the proven Full age fresh (MercadoLivreFullAgeService) and,
 * when a product crosses a burn band boundary (fromMonths) or reaches the next day of a daily band (band3), queues
 * ONLY that stock in the Firebase processing queue (processing/mercadolivre/pricing/...). The worker
 * "mercadolivre_pricing_queue" then applies the new minimum; the other listings do not change.
 * Schedule it in "maintenance-routines" once a day (e.g. "10 6 * * *").
 */
class MercadoLivreFullBurnRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_full_burn_deadline';
    public const REASON = 'full_burn_deadline';
    /** Mercado Livre age reads per company per run; the oldest reads go first, the rest waits for the next run. */
    private const MAX_AGE_READS = 40;
    /** A stored age older than this is read again (sales consume the oldest units). */
    private const AGE_MAX_DAYS = 7;
    private const SETTINGS_CLASS = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingSettings';

    public function __construct(
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreFullAgeService $ages,
        private readonly MercadoLivrePricingQueue $queue,
        private readonly MercadoLivrePricingAutomationService $pricing,
        private readonly ConfigService $configService,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Mercado Livre: vencimento da queima Full';
    }

    public function description(): string
    {
        return 'Confere a idade comprovada do estoque no Full e coloca na fila de preço só o produto que mudou de faixa '
            . 'de queima (ou chegou o passo diário da faixa crítica). Não altera preço e não varre os demais produtos.';
    }

    public function run(): array
    {
        if (!class_exists(self::SETTINGS_CLASS)) {
            return ['skipped_reason' => 'auto_pricing_policy_missing'];
        }
        $summary = [];
        foreach ($this->mercadoLivreService->listConnectedProviders() as $company) {
            try {
                $summary[(string) $company->getId()] = $this->runCompany($company, new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')));
            } catch (\Throwable $exception) {
                $summary[(string) $company->getId()] = ['error' => $exception->getMessage()];
            }
        }

        return $summary;
    }

    /** @return array<string, mixed> */
    public function runCompany(People $company, \DateTimeImmutable $now, bool $dryRun = false): array
    {
        $settingsClass = self::SETTINGS_CLASS;
        $companySettings = $this->configService->getConfig($company, $settingsClass::CONFIG_KEY);
        $overrides = $this->configService->getConfig($company, $settingsClass::OVERRIDES_KEY);
        $result = ['full_products' => 0, 'age_read' => 0, 'proven' => 0, 'due' => 0, 'queued' => 0, 'applied_now' => 0, 'due_products' => []];
        $reads = 0;

        $stocks = $this->fullStocks($company);
        // Oldest age reading first, so a big Full catalog is covered over a few runs.
        $records = [];
        foreach (array_keys($stocks) as $productId) {
            $records[$productId] = $this->ages->find($productId);
        }
        uksort($stocks, static fn (int $a, int $b): int => (string) ($records[$a]['read_at'] ?? '') <=> (string) ($records[$b]['read_at'] ?? ''));

        $due = [];
        foreach ($stocks as $productId => $stockIds) {
            $result['full_products']++;
            $settings = $settingsClass::resolve($companySettings, $overrides, $productId);
            $burn = (array) ($settings['fullBurn'] ?? []);
            if (empty($settings['enabled']) || empty($burn['enabled'])) {
                continue;
            }
            $itemId = $this->pricing->remoteItemId($productId);
            if ($itemId === '') {
                continue;
            }
            $record = $records[$productId];
            if (self::stale($record, $now) && $reads < self::MAX_AGE_READS) {
                $record = $this->ages->refresh($company, $productId, $itemId, !$dryRun);
                $reads++;
            }
            $processed = $this->ages->findState($productId)['stage'] ?? null;
            $days = MercadoLivreFullBurn::ageDays($record, $now);
            if (MercadoLivreFullBurn::due($burn, $days, is_string($processed) ? $processed : null)
                && !self::readToday($record, $now) && $reads < self::MAX_AGE_READS) {
                // Confirm the age before queuing: the oldest units may have been sold since the last reading.
                $record = $this->ages->refresh($company, $productId, $itemId, !$dryRun);
                $reads++;
                $days = MercadoLivreFullBurn::ageDays($record, $now);
            }
            if ($days !== null) {
                $result['proven']++;
            }
            if (MercadoLivreFullBurn::due($burn, $days, is_string($processed) ? $processed : null)) {
                $due[$productId] = $stockIds;
                $result['due_products'][] = ['product_id' => $productId, 'item_id' => $itemId, 'age_days' => $days,
                    'stage' => MercadoLivreFullBurn::stage($burn, $days), 'processed_stage' => $processed];
            }
        }
        $result['age_read'] = $reads;
        $result['due'] = count($due);
        if ($dryRun || $due === []) {
            return $result;
        }

        $ids = array_values(array_merge(...array_values($due)));
        if ($this->queue->enqueue((int) $company->getId(), $ids, self::REASON)) {
            $result['queued'] = count($ids);
        } else {
            // Without Firebase the same stocks are applied right away (same fallback as the ERP range trigger).
            $sync = $this->pricing->syncCompany($company, $ids, count($ids));
            $result['applied_now'] = count($ids);
            $result['sync'] = array_diff_key($sync, ['results' => true]);
        }

        return $result;
    }

    /** @return array<int, list<int>> product id => Full stock ids with auto price on */
    private function fullStocks(People $company): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT pi.id, pi.product_id
               FROM product_inventory pi
               INNER JOIN product p ON p.id = pi.product_id
               INNER JOIN inventory i ON i.id = pi.inventory_id
              WHERE p.company_id = ? AND p.active = 1 AND pi.auto_manage_price = 1 AND pi.minimum_price > 0 AND i.type = 'fulfillment'
              ORDER BY pi.product_id, pi.id",
            [(int) $company->getId()]
        );
        $stocks = [];
        foreach ($rows as $row) {
            $stocks[(int) $row['product_id']][] = (int) $row['id'];
        }

        return $stocks;
    }

    private static function stale(?array $record, \DateTimeImmutable $now): bool
    {
        $readAt = self::readAt($record);

        return $readAt === null || $readAt < $now->modify('-' . self::AGE_MAX_DAYS . ' days');
    }

    private static function readToday(?array $record, \DateTimeImmutable $now): bool
    {
        $readAt = self::readAt($record);

        return $readAt !== null && $readAt->setTimezone($now->getTimezone())->format('Y-m-d') === $now->format('Y-m-d');
    }

    private static function readAt(?array $record): ?\DateTimeImmutable
    {
        try {
            return is_array($record) && is_string($record['read_at'] ?? null) ? new \DateTimeImmutable($record['read_at']) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
