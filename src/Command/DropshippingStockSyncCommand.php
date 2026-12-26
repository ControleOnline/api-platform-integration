<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Dropshipping\DropshippingSupplierService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Pulls the stock of a dropshipping supplier into its own warehouse (api-platform-integration#533). Dry-run unless --apply.
 *
 *   dropshipping:stock:sync --domain=erp.example.com --company=1 --supplier=b2drop
 *   dropshipping:stock:sync --domain=erp.example.com --company=1 --supplier=b2drop --apply
 */
#[AsCommand(name: 'dropshipping:stock:sync', description: 'Sincroniza o estoque do fornecedor dropshipping no depósito separado dele (simulação, a menos que --apply).')]
class DropshippingStockSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly DropshippingSupplierService $suppliers,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('dropshipping:stock:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('supplier', null, InputOption::VALUE_REQUIRED, 'Chave do fornecedor (ex.: b2drop)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Grava; sem isso só mostra o que mudaria');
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
        $output = $this->output;
        $company = $this->entityManager->find(People::class, (int) $input->getOption('company'));
        $supplier = strtolower(trim((string) $input->getOption('supplier')));
        if (!$company instanceof People || $supplier === '') {
            $output->writeln('<error>Informe --company e --supplier.</error>');
            return Command::INVALID;
        }
        try {
            $result = $this->suppliers->syncStock($company, $supplier, !$input->getOption('apply'));
        } catch (SupplierException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
