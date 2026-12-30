<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Service\ComprasParaguai\ComprasParaguaiQuoteService;
use ControleOnline\Service\ComprasParaguai\ComprasParaguaiSettings;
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
 * Refreshes the Compras Paraguai quotes (api-platform-integration#576).
 *
 *   comprasparaguai:quotes:sync --domain=<t> --company=1 --dry-run [--category=caixa-de-som]
 *   comprasparaguai:quotes:sync --domain=<t> --company=1
 */
#[AsCommand(name: 'comprasparaguai:quotes:sync', description: 'Atualiza os orçamentos do Compras Paraguai (entrega / não entrega no Brasil) por categoria.')]
class ComprasParaguaiQuotesSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly ComprasParaguaiQuoteService $quotes,
        private readonly ComprasParaguaiSettings $settings,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('comprasparaguai:quotes:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('category', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Categoria (slug); padrão: as configuradas da empresa')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que mudaria; não grava');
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
        if (!$company instanceof People) {
            $this->output->writeln('<error>Informe --company (empresa existente).</error>');
            return Command::INVALID;
        }
        $categories = (array) $this->input->getOption('category');
        try {
            $result = $this->quotes->sync((int) $company->getId(), $this->settings->get($company), (bool) $this->input->getOption('dry-run'), $categories === [] ? null : $categories);
        } catch (SupplierException $exception) {
            $this->output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $this->output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
