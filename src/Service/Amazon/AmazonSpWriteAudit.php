<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\LoggerService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Audit trail of every write sent to Amazon: company, actor, operation, target and
 * outcome. Tokens and buyer data never reach this log.
 */
class AmazonSpWriteAudit
{
    private ?LoggerInterface $logger;

    public function __construct(
        ?LoggerService $loggerService = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
        $this->logger = $loggerService?->getLogger('Amazon');
    }

    public function record(People $company, string $operation, array $target, array $response): void
    {
        $this->logger?->info('Amazon SP-API write', [
            'company_id' => (int) $company->getId(),
            'actor' => $this->actor(),
            'operation' => $operation,
            'target' => $target,
            'success' => !empty($response['success']),
            'error' => $response['error'] ?? null,
            'reference' => $response['submission_id'] ?? $response['feed_id'] ?? null,
        ]);
    }

    private function actor(): ?string
    {
        $user = $this->tokenStorage?->getToken()?->getUser();

        return $user !== null ? $user->getUserIdentifier() : null;
    }
}
