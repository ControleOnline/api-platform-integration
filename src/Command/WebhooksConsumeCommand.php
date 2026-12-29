<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\FirestoreWebhookQueue;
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
 * empties the queue. Schedule it every minute (cron of the worker host).
 *
 *   webhooks:consume                         all providers, 100 events
 *   webhooks:consume --provider=ifood --limit=300
 *   webhooks:consume --dry-run               count what is queued, touch nothing
 *
 * Env: see AbstractWebhookWorkerCommand + WEBHOOK_FIRESTORE_PROJECT, WEBHOOK_FIRESTORE_CREDENTIALS.
 */
#[AsCommand(name: 'webhooks:consume', description: 'Processa os webhooks gravados no Firebase pelo receptor e esvazia a fila.')]
class WebhooksConsumeCommand extends AbstractWebhookWorkerCommand
{
    public function __construct(
        private readonly FirestoreWebhookQueue $queue,
        ConsolidationStore $consolidation,
        HttpKernelInterface $kernel,
        EntityManagerInterface $entityManager,
        ?DatabaseSwitchService $databaseSwitchService = null,
    ) {
        parent::__construct($consolidation, $kernel, $entityManager, $databaseSwitchService);
    }

    protected function configure(): void
    {
        $this
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Um provedor (ifood, food99, uber, whatsapp, whatsapp_cloud, github, asaas, clicksign, mercadolivre)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Eventos por rodada', '100')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'So conta a fila');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = $this->target($output);
        if (is_int($target)) {
            return $target;
        }

        $lock = (new LockFactory(new FlockStore()))->createLock('webhooks-consume', 600);
        if (!$lock->acquire()) {
            $output->writeln('Ja existe uma rodada em andamento.');

            return Command::SUCCESS;
        }

        try {
            $consumer = new WebhookConsumer($this->queue, $this->dispatcher($target), $this->consolidation, $this->afterEvent());
            $only = $input->getOption('provider');
            $r = $consumer->run(max(1, (int) $input->getOption('limit')), is_string($only) && $only !== '' ? $only : null, (bool) $input->getOption('dry-run'));
            $output->writeln(sprintf(
                'lidos=%d processados=%d falhas=%d mortos=%d adiados=%d api_indisponivel=%d (dry=%d)',
                $r['read'], $r['done'], $r['failed'], $r['dead'], $r['skipped'], $r['deferred'], $r['dry'],
            ));

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
