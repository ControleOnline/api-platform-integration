<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\ProductNcmPropagationService;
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
 * Sends the NCM of the ERP to the channels where the product is published (api-platform-integration#611).
 * Dry run unless --apply; products on the review list are skipped.
 *
 *   products:ncm:propagate --domain=erp.example.com --company=1 [--channel=mercadolivre] [--apply]
 */
#[AsCommand(name: 'products:ncm:propagate', description: 'Envia o NCM do ERP aos canais onde o produto está publicado (simulação, a menos que --apply).')]
class ProductsNcmPropagateCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductNcmPropagationService $propagation,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:ncm:propagate');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'Limita a um canal (ex.: mercadolivre)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só relata (é o padrão)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Envia de verdade aos canais')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída em JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }
        if ($input->getOption('apply') && $input->getOption('dry-run')) {
            $output->writeln('<error>Use --dry-run ou --apply, não os dois.</error>');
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
        $report = $this->propagation->propagate($company, $this->input->getOption('channel') ?: null, (bool) $this->input->getOption('apply'));
        if ($this->input->getOption('json')) {
            $this->output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }
        $this->output->writeln($report['dry_run'] ? 'SIMULAÇÃO' : 'APLICADO');
        foreach ($report['channels'] as $channel => $counts) {
            $this->output->writeln($channel . ': ' . json_encode($counts));
        }
        foreach ($report['details'] as $row) {
            $this->output->writeln(sprintf('  #%d %s erp=%s remoto=%s -> %s %s', $row['product_id'], $row['listing'], $row['erp_ncm'], $row['remote_ncm'] ?? '-', $row['status'], $row['message'] ?? ''));
        }

        return Command::SUCCESS;
    }
}
