<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\LoggerService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Audit trail of every write sent to Shopee: company, shop, actor, operation,
 * target and outcome. Tokens and buyer data never reach this log.
 */
class ShopeeWriteAudit
{
    private ?LoggerInterface $logger;

    public function __construct(
        ?LoggerService $loggerService = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
        $this->logger = $loggerService?->getLogger('Shopee');
    }

    public function record(People $company, string $operation, array $target, array $response): void
    {
        $this->logger?->info('Shopee write', [
            'company_id' => (int) $company->getId(),
            'actor' => $this->actor(),
            'operation' => $operation,
            'target' => $target,
            'success' => !empty($response['success']),
            'error' => $response['error'] ?? null,
            'failures' => array_slice(is_array($response['failures'] ?? null) ? $response['failures'] : [], 0, 20),
        ]);
    }

    private function actor(): ?string
    {
        $user = $this->tokenStorage?->getToken()?->getUser();

        return $user !== null ? $user->getUserIdentifier() : null;
    }
}
