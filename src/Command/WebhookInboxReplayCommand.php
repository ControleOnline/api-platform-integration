<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Service\WebhookInbox\WebhookInboxConfig;
use ControleOnline\Service\WebhookInbox\WebhookInboxReplayer;
use ControleOnline\Service\WebhookInbox\WebhookRoutes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Replays the events stored by webhook.controleonline.com to the API handlers
 * (api-platform-integration#486). Meant for the worker cron (every minute):
 *
 *   webhook:inbox:replay                       all integrations, 50 events each
 *   webhook:inbox:replay --integration=ifood --limit=200
 *
 * Env: WEBHOOK_INBOX_BASE_URL, WEBHOOK_INBOX_TOKEN, WEBHOOK_REPLAY_TARGET (see WebhookInboxConfig).
 * An integration whose inbox fails does not stop the others; the exit code reports it.
 */
#[AsCommand(name: 'webhook:inbox:replay', description: 'Reprocessa na API os webhooks guardados pelo receptor webhook.controleonline.com.')]
class WebhookInboxReplayCommand extends Command
{
    public function __construct(private readonly WebhookInboxReplayer $replayer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('integration', null, InputOption::VALUE_REQUIRED, 'Uma integracao (' . implode(', ', WebhookRoutes::INTEGRATIONS) . '); padrao: todas')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Eventos por integracao nesta rodada', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $only = $input->getOption('integration');
        $integrations = is_string($only) && $only !== '' ? [$only] : WebhookRoutes::INTEGRATIONS;
        $base = WebhookInboxConfig::env('WEBHOOK_INBOX_BASE_URL');
        $token = WebhookInboxConfig::token();
        $target = WebhookInboxConfig::env('WEBHOOK_REPLAY_TARGET');
        if ($base === '' || $token === '' || $target === '') {
            $output->writeln('<error>WEBHOOK_INBOX_BASE_URL, WEBHOOK_INBOX_TOKEN e WEBHOOK_REPLAY_TARGET sao obrigatorios.</error>');

            return Command::FAILURE;
        }

        $exit = Command::SUCCESS;
        foreach ($integrations as $integration) {
            try {
                $r = $this->replayer->replay($integration, $base, $token, $target, max(1, (int) $input->getOption('limit')));
                $output->writeln(sprintf(
                    '%s: lidos=%d consolidados=%d falhas=%d adiados=%d erros_inbox=%d',
                    $integration,
                    $r['read'],
                    $r['consolidated'],
                    $r['failed'],
                    $r['deferred'],
                    $r['inbox_errors'],
                ));
                if ($r['inbox_errors'] > 0) {
                    $exit = Command::FAILURE;
                }
            } catch (\Throwable $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $integration, $exception->getMessage()));
                $exit = Command::FAILURE;
            }
        }

        return $exit;
    }
}
