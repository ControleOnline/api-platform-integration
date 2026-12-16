<?php

namespace ControleOnline\Service\Marketplace\Jobs;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\iFoodService;
use Doctrine\ORM\EntityManagerInterface;

/** Reads the remote iFood menu snapshot in the integrations queue (api-platform-integration#176). */
class IfoodMenuImportJob extends AbstractMarketplaceJobProcessor
{
    public const TYPE = 'ifood_menu_import';

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly iFoodService $iFoodService,
    ) {
        parent::__construct($entityManager);
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    protected function run(People $company, array $params, Import $import): array
    {
        $result = $this->iFoodService->importRemoteMenuSnapshot($company);
        $result = is_array($result) ? $result : ['data' => $result];
        if ((int) ($result['errno'] ?? 0) !== 0) {
            return ['success' => false, 'error' => (string) ($result['errmsg'] ?? 'ifood_error'), 'result' => $result];
        }

        return ['success' => true, 'result' => $result];
    }
}
