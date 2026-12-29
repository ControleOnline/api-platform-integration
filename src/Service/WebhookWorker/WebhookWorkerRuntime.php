<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\DatabaseSwitchService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What runs a stored event inside the API, shared by webhooks:consume / webhooks:replay-dead and the
 * internal endpoint of the separate worker (api-community#1086): the dispatcher (kernel in-process or
 * HTTP, WEBHOOK_CONSUME_MODE=kernel|http) and the hook that returns to the central database.
 */
final class WebhookWorkerRuntime
{
    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?DatabaseSwitchService $databaseSwitchService = null,
    ) {
    }

    public function dispatcher(string $target): WebhookDispatcher
    {
        return strtolower(WorkerEnv::get('WEBHOOK_CONSUME_MODE')) === 'http'
            ? new HttpWebhookDispatcher($target)
            : new KernelWebhookDispatcher($this->kernel, $target);
    }

    public function afterEvent(): \Closure
    {
        return function (): void {
            // A handler may have switched to a tenant database: come back to the central one before consolidating.
            $this->databaseSwitchService?->switchBackToOriginalDatabase();
            $this->entityManager->clear();
        };
    }
}
