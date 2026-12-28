<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpListingPublisher;
use ControleOnline\Service\DatabaseSwitchService;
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
 * Prepares (and, for ONE pilot product, publishes) the company's active products on Amazon (api-platform-integration#613).
 *
 *   amazon:listings:publish --domain=erp.example.com --company=1 --dry-run              report only (default)
 *   amazon:listings:publish --domain=erp.example.com --company=1 --sku=ABC --apply      pilot: 1 product, then stops
 */
#[AsCommand(name: 'amazon:listings:publish', description: 'Prepara a publicação dos produtos ativos na Amazon (padrão: --dry-run); com --apply publica só 1 produto piloto.')]
class AmazonListingsPublishCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly AmazonSpListingPublisher $publisher,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('amazon:listings:publish');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada à Amazon')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'SKU a considerar (repetível)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Máximo de produtos no relatório', '50')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só relatório (é o padrão)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Publica de verdade UM produto piloto (precisa da conta autorizada)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída em JSON');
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
        $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company com o ID da empresa.</error>');
            return Command::INVALID;
        }
        if ($input->getOption('apply') && $input->getOption('dry-run')) {
            $output->writeln('<error>Use --dry-run ou --apply, não os dois.</error>');
            return Command::INVALID;
        }
        $baseUrl = 'https://' . trim((string) $input->getOption('domain'));
        $report = $this->publisher->run($company, (array) $input->getOption('sku'), (int) $input->getOption('limit'), (bool) $input->getOption('apply'), $baseUrl);

        if ($input->getOption('json') || empty($report['success'])) {
            $output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return !empty($report['success']) ? Command::SUCCESS : Command::FAILURE;
        }
        $c = $report['counts'];
        $output->writeln(sprintf(
            '%s · conta %s · depósito %s · produtos %d: prontos %d, bloqueados %d (oferta em ASIN existente %d, listing novo %d), publicados %d',
            $report['dry_run'] ? 'DRY-RUN' : 'PILOTO', $report['connected'] ? 'conectada' : 'não conectada',
            (string) ($report['stock_inventory_id'] ?? 'sem depósito'), $c['products'], $c['ready'], $c['blocked'], $c['offer'], $c['listing'], $c['published']
        ));
        foreach ($report['issue_totals'] as $issue => $total) {
            $output->writeln(sprintf('  %4d × %s', $total, $issue));
        }

        return Command::SUCCESS;
    }
}
