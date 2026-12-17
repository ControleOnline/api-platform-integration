<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MarketplaceClientLinkService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Makes the buyers of already imported marketplace orders appear in Clientes (api-platform-integration#357).
 *
 *   marketplace:clients:link --domain=<t> --company=<id> [--app=MercadoLivre] --dry-run   counts only
 *   marketplace:clients:link --domain=<t> --company=<id> [--app=MercadoLivre]             creates the links (backup in var/backups)
 *   marketplace:clients:link --domain=<t> --restore=<backup.json> [--dry-run]             removes the links it created
 */
#[AsCommand(name: 'marketplace:clients:link', description: 'Cria o vínculo de cliente dos compradores já importados do marketplace (com prévia, backup e volta).')]
class MarketplaceClientLinkCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MarketplaceClientLinkService $linkService,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('marketplace:clients:link');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) vendedora')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'App dos pedidos importados', 'MercadoLivre')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Remove os vínculos criados que estão neste backup')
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
        try {
            $result = ($file = $input->getOption('restore'))
                ? $this->linkService->restore((string) $file, $dryRun)
                : $this->link((int) $input->getOption('company'), (string) $input->getOption('app'), $dryRun);
        } catch (\InvalidArgumentException $exception) {
            $this->output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::INVALID;
        }
        $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function link(int $company, string $app, bool $dryRun): array
    {
        $count = function () use ($company, $app): array {
            $plan = $this->linkService->plan($company, $app);

            return ['pending' => count($plan['pending'])] + $plan;
        };
        $result = ['dry_run' => $dryRun, 'before' => $count()];
        if ($dryRun) {
            return $result;
        }
        $backupDir = (string) ($this->input->getOption('backup-dir') ?: getcwd() . '/var/backups');

        return $result + ['applied' => $this->linkService->apply($company, $app, $backupDir), 'after' => $count()];
    }
}
