<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreClientMergeService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * One person per Mercado Livre buyer, for the sales already imported (api-platform-integration#361).
 *
 *   mercadolivre:clients:merge --domain=<t> --company=<id> --dry-run               counts only
 *   mercadolivre:clients:merge --domain=<t> --company=<id>                         identifies and merges (backup in var/backups)
 *   mercadolivre:clients:merge --domain=<t> --restore=<backup.json> [--dry-run]    undoes it
 */
#[AsCommand(name: 'mercadolivre:clients:merge', description: 'Reúne as pessoas que são o mesmo comprador do Mercado Livre (com prévia, backup e volta).')]
class MercadoLivreClientsMergeCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivreClientMergeService $mergeService,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:clients:merge');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) vendedora')
            ->addOption('max-percent', null, InputOption::VALUE_REQUIRED, 'Não aplica se reunir mais que este percentual dos clientes', '60')
            ->addOption('max-orders', null, InputOption::VALUE_REQUIRED, 'Não aplica se algum comprador tiver mais pedidos que isto', '50')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Desfaz a partir de um backup deste comando')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup (padrão: var/backups)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $input = $this->input;
        $dryRun = (bool) $input->getOption('dry-run');
        if (!$dryRun && !$this->lock->acquire()) {
            $this->output->writeln('<error>Outra execução deste comando está em andamento.</error>');
            return Command::FAILURE;
        }
        $company = (int) $input->getOption('company');
        try {
            if ($file = $input->getOption('restore')) {
                $result = $this->mergeService->restore((string) $file, $dryRun);
            } else {
                $result = ['dry_run' => $dryRun];
                if (!$dryRun) {
                    $result['applied'] = $this->mergeService->apply(
                        $company,
                        (string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups'),
                        (float) $input->getOption('max-percent'),
                        (int) $input->getOption('max-orders'),
                    );
                }
                $result[$dryRun ? 'plan' : 'after'] = $this->mergeService->summarize($this->mergeService->plan($company));
            }
        } catch (\InvalidArgumentException $exception) {
            $this->output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::INVALID;
        }
        $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
