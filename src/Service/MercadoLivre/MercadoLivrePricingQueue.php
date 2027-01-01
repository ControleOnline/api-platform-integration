<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\RealtimeFirebase\FirebaseMessagingAccount;
use ControleOnline\Service\RealtimeFirebase\RealtimeDatabaseClient;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Processing queue of the single Mercado Livre price routine (api-platform-integration#664), in the Firebase
 * Realtime Database. A trigger (new ERP price range of a stock, i.e. price, cost or rule changed in the ERP) queues
 * only the affected stocks; the worker routine "mercadolivre_pricing_queue" applies the price of those stocks on
 * Mercado Livre and removes them. Nothing sweeps every product.
 */
class MercadoLivrePricingQueue
{
    public function __construct(
        private readonly FirebaseMessagingAccount $account,
        private readonly RealtimeDatabaseClient $database,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function isAvailable(): bool
    {
        return $this->account->isConfigured();
    }

    /**
     * @param list<int> $productInventoryIds
     * @return bool false when Firebase is not configured or the write failed (the caller applies right away)
     */
    public function enqueue(int $companyId, array $productInventoryIds, string $reason): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }
        $children = MercadoLivrePricingQueueKeys::enqueueChildren($this->tenantKey(), $companyId, $productInventoryIds, $reason);
        if ($children === []) {
            return true;
        }
        try {
            $this->database->update('', $children);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /** @return array<int, list<int>> company id => queued stock ids */
    public function pending(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        return MercadoLivrePricingQueueKeys::parsePending(
            $this->database->get(MercadoLivrePricingQueueKeys::tenantPath($this->tenantKey()))
        );
    }

    /** @param list<int> $productInventoryIds */
    public function ack(int $companyId, array $productInventoryIds): void
    {
        $children = MercadoLivrePricingQueueKeys::ackChildren($this->tenantKey(), $companyId, $productInventoryIds);
        if ($children !== []) {
            $this->database->update('', $children);
        }
    }

    /** Resolved per call: a worker switches tenant databases between runs. */
    private function tenantKey(): string
    {
        return MercadoLivrePricingQueueKeys::tenantKey((string) $this->entityManager->getConnection()->getDatabase());
    }
}
