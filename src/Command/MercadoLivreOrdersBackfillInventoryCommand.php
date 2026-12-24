<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Fills the warehouse (out_inventory) of the ML sales imported before the stock load, by logistic type, without
 * moving stock (api-platform-integration#500).
 *
 *   mercadolivre:orders:backfill-inventory --domain=erp.example.com --company=1 --dry-run   preview
 *   mercadolivre:orders:backfill-inventory --domain=erp.example.com --company=1             fills (backup file kept)
 *   mercadolivre:orders:backfill-inventory --domain=erp.example.com --company=1 --revert=<file id>
 */
#[AsCommand(name: 'mercadolivre:orders:backfill-inventory', description: 'Preenche o depósito de saída das vendas do Mercado Livre anteriores à carga do estoque, pelo tipo logístico, sem mexer no saldo (com --dry-run e --revert).')]
class MercadoLivreOrdersBackfillInventoryCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreStockService $stockService,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:orders:backfill-inventory');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria')
            ->addOption('revert', null, InputOption::VALUE_REQUIRED, 'ID do arquivo de backup a desfazer');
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
        $company = $this->entityManager->getRepository(People::class)->find((int) $this->input->getOption('company'));
        if (!$company instanceof People) {
            $this->output->writeln('<error>Informe --company com o ID da empresa.</error>');
            return Command::INVALID;
        }

        $revert = $this->input->getOption('revert');
        $result = $revert !== null && $revert !== ''
            ? $this->stockService->revertOutInventoryBackfill($company, (int) $revert)
            : $this->stockService->backfillOutInventory($company, (bool) $this->input->getOption('dry-run'));

        $this->output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return !empty($result['success']) ? Command::SUCCESS : Command::FAILURE;
    }
}
