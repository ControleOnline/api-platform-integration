<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Service\WebhookWorker\DeadLetterReplayer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Reprocesses the webhooks that died (api-platform-integration#455): reads the `dead` rows of
 * webhook_consolidation (central database, payload kept for 90 days) and sends them to the current
 * handler again. Run by hand after fixing the cause (handler bug, missing tenant config...).
 *
 *   webhooks:replay-dead --dry-run                                 count what would be replayed
 *   webhooks:replay-dead --provider=ifood --since="2026-12-29 08:00"
 *   webhooks:replay-dead --limit=500
 *
 * --since filters by the time the provider delivered the event (received_at, UTC).
 */
#[AsCommand(name: 'webhooks:replay-dead', description: 'Reprocessa os webhooks mortos guardados no banco central.')]
class WebhooksReplayDeadCommand extends AbstractWebhookWorkerCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Um provedor (ifood, food99, uber, whatsapp, whatsapp_cloud, github, asaas, clicksign, mercadolivre)')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'So eventos recebidos a partir deste horario UTC (ex.: "2026-12-29 08:00")')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Eventos por execucao', '100')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'So conta os mortos que seriam reprocessados');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $since = null;
        if (is_string($input->getOption('since')) && $input->getOption('since') !== '') {
            try {
                $since = new \DateTimeImmutable($input->getOption('since'), new \DateTimeZone('UTC'));
            } catch (\Exception) {
                $output->writeln('<error>--since invalido.</error>');

                return Command::INVALID;
            }
        }
        $target = $this->target($output);
        if (is_int($target)) {
            return $target;
        }

        // One replay at a time; it only reads dead rows, which are no longer queued for the worker.
        $lock = (new LockFactory(new FlockStore()))->createLock('webhooks-consume', 600);
        if (!$lock->acquire()) {
            $output->writeln('Ja existe uma rodada do worker em andamento; tente de novo em instantes.');

            return Command::FAILURE;
        }

        try {
            $provider = $input->getOption('provider');
            $r = (new DeadLetterReplayer($this->consolidation, $this->dispatcher($target), $this->afterEvent()))->replay(
                is_string($provider) && $provider !== '' ? $provider : null,
                $since,
                max(1, (int) $input->getOption('limit')),
                (bool) $input->getOption('dry-run'),
            );
            $output->writeln(sprintf(
                'mortos_lidos=%d reprocessados=%d continuam_mortos=%d api_indisponivel=%d sem_payload=%d (dry=%d)',
                $r['read'], $r['done'], $r['dead'], $r['deferred'], $r['invalid'], $r['dry'],
            ));

            return $r['deferred'] > 0 ? Command::FAILURE : Command::SUCCESS;
        } catch (\Throwable $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
