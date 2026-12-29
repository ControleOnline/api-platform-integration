<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\HttpWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Shared runtime of the webhook worker commands (api-platform-integration#455): flag, target API,
 * dispatcher (kernel in-process or HTTP) and the hook that returns to the central database.
 *
 * Env: WEBHOOKS_CONSUME_ENABLED=1 (flag), WEBHOOK_REPLAY_TARGET (API base URL, sets the host the handlers
 * see), WEBHOOK_CONSUME_MODE=kernel|http (default kernel).
 */
abstract class AbstractWebhookWorkerCommand extends Command
{
    public function __construct(
        protected readonly ConsolidationStore $consolidation,
        private readonly HttpKernelInterface $kernel,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?DatabaseSwitchService $databaseSwitchService = null,
    ) {
        parent::__construct();
    }

    /** Returns the target API, or the exit code after printing why the command must not run (flag off = success). */
    protected function target(OutputInterface $output): string|int
    {
        if (!WorkerEnv::enabled('WEBHOOKS_CONSUME_ENABLED')) {
            $output->writeln('Worker de webhooks desligado (WEBHOOKS_CONSUME_ENABLED != 1).');

            return Command::SUCCESS;
        }
        $target = WorkerEnv::get('WEBHOOK_REPLAY_TARGET');
        if (!in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $output->writeln('<error>WEBHOOK_REPLAY_TARGET e obrigatorio (ex.: https://api.controleonline.com).</error>');

            return Command::FAILURE;
        }

        return $target;
    }

    protected function dispatcher(string $target): WebhookDispatcher
    {
        return strtolower(WorkerEnv::get('WEBHOOK_CONSUME_MODE')) === 'http'
            ? new HttpWebhookDispatcher($target)
            : new KernelWebhookDispatcher($this->kernel, $target);
    }

    protected function afterEvent(): \Closure
    {
        return function (): void {
            // A handler may have switched to a tenant database: come back to the central one before consolidating.
            $this->databaseSwitchService?->switchBackToOriginalDatabase();
            $this->entityManager->clear();
        };
    }
}
