<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullBurnRoutine;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Burn deadline trigger of the Mercado Livre price routine for one company (api-platform-integration#767).
 *
 *   mercadolivre:full-burn:check --domain=<t> --company=1 --dry-run   proven Full age and the products whose burn stage is due (nothing stored or queued)
 *   mercadolivre:full-burn:check --domain=<t> --company=1             same as the daily routine: stores the ages and queues only the due stocks
 */
#[AsCommand(name: 'mercadolivre:full-burn:check', description: 'Confere o vencimento da queima Full e põe na fila de preço só os produtos que mudaram de faixa.')]
class MercadoLivreFullBurnCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivreFullBurnRoutine $routine,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:full-burn:check');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra idades e produtos vencidos (não grava nem enfileira)');
    }

    protected function runCommand(): int
    {
        $company = $this->entityManager->getRepository(People::class)->find((int) $this->input->getOption('company'));
        if (!$company instanceof People) {
            $this->output->writeln('<error>Empresa não encontrada.</error>');
            return Command::INVALID;
        }
        $result = $this->routine->runCompany($company, new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')), (bool) $this->input->getOption('dry-run'));
        $this->output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
