<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\WebhookInbox\WebhookInboxConfig;
use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\FirestoreWebhookQueue;
use ControleOnline\Service\WebhookWorker\HttpWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\WebhookConsumer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Worker of the webhooks (api-platform-integration#455): reads the Firestore queue written by
 * webhook.controleonline.com, runs the current handlers, consolidates in the central database and
 * empties the queue. Schedule it every minute (Cloud Scheduler / cron of the worker host).
 *
 *   webhooks:consume                         all providers, 100 events
 *   webhooks:consume --provider=ifood --limit=300
 *   webhooks:consume --dry-run               count what is queued, touch nothing
 *
 * FLAG: does nothing unless WEBHOOKS_CONSUME_ENABLED=1 (the old capture path keeps working meanwhile).
 * Env: WEBHOOK_FIRESTORE_PROJECT, WEBHOOK_FIRESTORE_CREDENTIALS, WEBHOOK_REPLAY_TARGET (API base URL, sets
 * the host the handlers see), WEBHOOK_CONSUME_MODE=kernel|http (default kernel: in-process).
 */
#[AsCommand(name: 'webhooks:consume', description: 'Processa os webhooks gravados no Firebase pelo receptor e esvazia a fila.')]
class WebhooksConsumeCommand extends Command
{
    public function __construct(
        private readonly FirestoreWebhookQueue $queue,
        private readonly ConsolidationStore $consolidation,
        private readonly HttpKernelInterface $kernel,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?DatabaseSwitchService $databaseSwitchService = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Um provedor (ifood, food99, uber, whatsapp, github, asaas, clicksign, mercadolivre)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Eventos por rodada', '100')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'So conta a fila');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!in_array(strtolower(WebhookInboxConfig::env('WEBHOOKS_CONSUME_ENABLED')), ['1', 'true', 'yes', 'on'], true)) {
            $output->writeln('webhooks:consume desligado (WEBHOOKS_CONSUME_ENABLED != 1).');

            return Command::SUCCESS;
        }
        if (WebhookInboxConfig::receiverEnabled()) {
            $output->writeln('<error>WEBHOOK_RECEIVER_MODE=1 neste host: o worker nao pode ser o receptor.</error>');

            return Command::FAILURE;
        }
        $target = WebhookInboxConfig::env('WEBHOOK_REPLAY_TARGET');
        if ($target === '') {
            $output->writeln('<error>WEBHOOK_REPLAY_TARGET e obrigatorio (ex.: https://api.controleonline.com).</error>');

            return Command::FAILURE;
        }

        $lock = (new LockFactory(new FlockStore()))->createLock('webhooks-consume', 600);
        if (!$lock->acquire()) {
            $output->writeln('Ja existe uma rodada em andamento.');

            return Command::SUCCESS;
        }

        try {
            $dispatcher = strtolower(WebhookInboxConfig::env('WEBHOOK_CONSUME_MODE')) === 'http'
                ? new HttpWebhookDispatcher($target)
                : new KernelWebhookDispatcher($this->kernel, $target);
            $consumer = new WebhookConsumer($this->queue, $dispatcher, $this->consolidation, function (): void {
                // A handler may have switched to a tenant database: come back to the central one before consolidating.
                $this->databaseSwitchService?->switchBackToOriginalDatabase();
                $this->entityManager->clear();
            });
            $only = $input->getOption('provider');
            $r = $consumer->run(max(1, (int) $input->getOption('limit')), is_string($only) && $only !== '' ? $only : null, (bool) $input->getOption('dry-run'));
            $output->writeln(sprintf('lidos=%d processados=%d falhas=%d mortos=%d adiados=%d (dry=%d)', $r['read'], $r['done'], $r['failed'], $r['dead'], $r['skipped'], $r['dry']));

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
