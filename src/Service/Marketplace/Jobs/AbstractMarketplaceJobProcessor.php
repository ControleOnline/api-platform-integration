<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\Imports\ImportProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A queued integration job (api-platform-integration#176): reads the recorded parameters, runs the work for
 * the company and stores the result as JSON in the Import feedback. A failure is stored as {"error": ...} and
 * rethrown, so the imports worker marks the job as error.
 */
abstract class AbstractMarketplaceJobProcessor implements ImportProcessorInterface
{
    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
    ) {}

    abstract protected function run(People $company, array $params, Import $import): array;

    public function process(Import $import): void
    {
        $company = $import->getPeople();
        if (!$company instanceof People) {
            throw new \RuntimeException('Job sem empresa.');
        }

        $startedAt = date(DATE_ATOM);
        try {
            $result = $this->run($company, MarketplaceJobService::params($import), $import);
        } catch (\Throwable $exception) {
            $this->store($import, ['error' => $exception->getMessage(), 'started_at' => $startedAt, 'finished_at' => date(DATE_ATOM)], 'error');
            throw $exception;
        }

        if (($result['success'] ?? true) === false) {
            $this->store($import, $result + ['started_at' => $startedAt, 'finished_at' => date(DATE_ATOM)], 'error');
            throw new \RuntimeException((string) ($result['error'] ?? 'job_failed'));
        }

        $this->store($import, $result + ['started_at' => $startedAt, 'finished_at' => date(DATE_ATOM)], 'done');
    }

    public function getExampleCsv(): array
    {
        return [];
    }

    private function store(Import $import, array $result, string $state): void
    {
        if (!$this->entityManager->isOpen()) {
            return;
        }
        $import = $this->entityManager->contains($import) ? $import : $this->entityManager->find(Import::class, $import->getId());
        if (!$import instanceof Import) {
            return;
        }
        $import->setFeedback((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        // The exact status (#186): the imports worker's own "done" may resolve to "processing" in this tenant.
        $import->setStatus(MarketplaceJobService::exactStatus($this->entityManager, 'pending', $state));
        $this->entityManager->persist($import);
        $this->entityManager->flush();
    }
}
