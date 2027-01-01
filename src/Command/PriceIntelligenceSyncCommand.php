<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\PriceIntelligence\ChannelPricingReport;
use ControleOnline\Service\PriceIntelligence\PriceIntelligenceService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 *   price-intelligence:sync --domain=<t> --company=1 --source=whatsapp|competitors|report --dry-run [--product=<id>]
 *
 * "report" prints the per channel pricing before/after (#604) and never writes.
 */
#[AsCommand(name: 'price-intelligence:sync', description: 'Lê catálogos de WhatsApp de fornecedores ou preços da concorrência de uma empresa.')]
class PriceIntelligenceSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly PriceIntelligenceService $intelligence,
        private readonly EntityManagerInterface $entityManager,
        private readonly ChannelPricingReport $report,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('price-intelligence:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'whatsapp, competitors ou report')
            ->addOption('product', null, InputOption::VALUE_REQUIRED, 'Só este produto (report)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Não grava');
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
        $company = $this->entityManager->find(People::class, (int) $this->input->getOption('company'));
        $source = (string) $this->input->getOption('source');
        if (!$company instanceof People || !in_array($source, ['whatsapp', 'competitors', 'report'], true)) {
            $this->output->writeln('<error>Informe --company e --source=whatsapp|competitors|report.</error>');
            return Command::INVALID;
        }
        $dryRun = (bool) $this->input->getOption('dry-run');
        $product = (int) $this->input->getOption('product');
        $result = match ($source) {
            'whatsapp' => $this->intelligence->syncWhatsAppCatalogs($company, $dryRun),
            'competitors' => $this->intelligence->collectCompetitorPrices($company, $dryRun),
            default => $this->report->build($company, $product > 0 ? $product : null),
        };
        $this->output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
