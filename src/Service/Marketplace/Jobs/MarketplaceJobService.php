<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Service\FileService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Common queue of the heavy integration work (api-platform-integration#176).
 *
 * The request only records what to run: a JSON file with the parameters and an Import row in "open". The
 * imports worker (import:start, cron job 4) runs it through the processor of its type and stores the result
 * as JSON in the feedback, so the integration screen shows queued / processing / done / error and the history.
 */
class MarketplaceJobService
{
    /** Job types of each integration screen. */
    public const TYPES = [
        'mercadolivre' => ['ml_stock_preview', 'ml_stock_load', 'ml_orders_backfill', 'ml_finance_sync', 'ml_fees_sync', 'ml_label_cache'],
        // Estimated purchases / real costs (api-platform-products#32, api-platform-integration#183).
        'products' => ['estimated_costs_generate', 'estimated_costs_apply'],
        'ifood' => ['ifood_menu_sync', 'ifood_menu_import'],
    ];

    private const HISTORY_LIMIT = 20;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FileService $fileService,
        private readonly StatusService $statusService,
    ) {}

    public static function providerOf(string $type): ?string
    {
        foreach (self::TYPES as $provider => $types) {
            if (in_array($type, $types, true)) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * Records a job for the worker. A job of the same type still queued or running for the company is returned
     * instead of a second one (clicking twice does not run twice).
     */
    public function enqueue(People $company, string $type, array $params = [], ?People $createdBy = null, bool $continuation = false): array
    {
        if (self::providerOf($type) === null) {
            throw new \InvalidArgumentException('unknown_job_type');
        }

        foreach ($continuation ? [] : $this->list($company, [$type], 5) as $job) {
            if (in_array($job['state'], ['queued', 'processing'], true)) {
                return $job + ['already_queued' => true];
            }
        }

        $file = $this->fileService->addFile(
            $company,
            (string) json_encode(['type' => $type, 'params' => $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'import',
            sprintf('%s-%s.json', $type, date('YmdHis')),
            'text',
            'json'
        );

        $import = new Import();
        $import->setImportType($type);
        // imports.file_format is an enum('csv','xml') in the tenants; the job request is a JSON file.
        $import->setFileFormat('csv');
        $import->setFile($file);
        $import->setPeople($company);
        $import->setCreatedBy($createdBy);
        $import->setStatus($this->statusService->discoveryStatus('open', 'open', 'integration'));
        $this->entityManager->persist($import);
        $this->entityManager->flush();

        return $this->describe($import);
    }

    /** @return list<array> newest first */
    public function list(People $company, array $types, int $limit = self::HISTORY_LIMIT): array
    {
        if ($types === []) {
            return [];
        }

        $imports = $this->entityManager->getRepository(Import::class)->findBy(
            ['people' => $company, 'importType' => array_values($types)],
            ['id' => 'DESC'],
            max(1, min($limit, 100))
        );

        return array_map(fn (Import $import): array => $this->describe($import), $imports);
    }

    public function find(People $company, int $id): ?array
    {
        $import = $this->entityManager->getRepository(Import::class)->findOneBy(['id' => $id, 'people' => $company]);

        return $import instanceof Import && self::providerOf($import->getImportType()) !== null ? $this->describe($import) : null;
    }

    /** Parameters recorded with the job. */
    public static function params(Import $import): array
    {
        // getContent() without true returns base64 (#186).
        $content = $import->getFile()?->getContent(true);
        $decoded = is_string($content) ? json_decode($content, true) : null;

        return is_array($decoded['params'] ?? null) ? $decoded['params'] : [];
    }

    /**
     * Status of the integration context with exactly this label, created when missing. StatusService's
     * discoveryStatus() falls back to any status with the same real status, which turns "done" into
     * "processing" in tenants that never had a "done" import (#186).
     */
    public static function exactStatus(EntityManagerInterface $entityManager, string $realStatus, string $name): Status
    {
        $status = $entityManager->getRepository(Status::class)->findOneBy([
            'realStatus' => $realStatus,
            'status' => $name,
            'context' => 'integration',
        ]);
        if ($status instanceof Status) {
            return $status;
        }

        $status = new Status();
        $status->setRealStatus($realStatus);
        $status->setStatus($name);
        $status->setContext('integration');
        $status->setVisibility('1');
        $status->setNotify(1);
        $status->setSystem(0);
        $status->setColor('');
        $entityManager->persist($status);
        $entityManager->flush();

        return $status;
    }

    public function describe(Import $import): array
    {
        $realStatus = strtolower((string) $import->getStatus()?->getRealStatus());
        $status = strtolower((string) $import->getStatus()?->getStatus());
        $state = match (true) {
            $realStatus === 'open' => 'queued',
            $status === 'processing' => 'processing',
            $status === 'error' => 'error',
            $status === 'done' => 'done',
            default => $status ?: 'queued',
        };
        $feedback = $import->getFeedback();
        $result = is_string($feedback) ? json_decode($feedback, true) : null;
        // A job whose processor stored its finished result is done even if the status row lagged (#186).
        if ($state === 'processing' && is_array($result) && isset($result['finished_at'])) {
            $state = isset($result['error']) ? 'error' : 'done';
        }

        return [
            'id' => $import->getId(),
            'type' => $import->getImportType(),
            'provider' => self::providerOf($import->getImportType()),
            'state' => $state,
            'queued_at' => $import->getUploadDate()->format(DATE_ATOM),
            'created_by' => $import->getCreatedBy()?->getName(),
            'result' => is_array($result) ? $result : null,
            'error' => !is_array($result) && $feedback !== null ? $feedback : ($result['error'] ?? null),
        ];
    }
}
