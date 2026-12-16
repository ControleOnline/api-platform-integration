<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Queues the Mercado Livre initial stock preview or load for the worker, the same job as the integration screen
 * (api-platform-integration#206). Always with --domain=<tenant domain>.
 *
 *   mercadolivre:stock:job --domain=erp.example.com --company=1 --type=preview --wait
 *   mercadolivre:stock:job --domain=erp.example.com --company=1 --type=load --wait
 *   mercadolivre:stock:job --domain=erp.example.com --company=1 --show=12        state and result of a job
 */
#[AsCommand(name: 'mercadolivre:stock:job', description: 'Enfileira a prévia ou a carga do estoque inicial do Mercado Livre (o mesmo job da tela) e acompanha o resultado.')]
class MercadoLivreStockJobCommand extends DefaultCommand
{
    private const TYPES = ['preview' => 'ml_stock_preview', 'load' => 'ml_stock_load'];

    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MarketplaceJobService $jobService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:stock:job');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'preview ou load')
            ->addOption('show', null, InputOption::VALUE_REQUIRED, 'Mostra o estado e o resultado de um job')
            ->addOption('wait', null, InputOption::VALUE_NONE, 'Espera o worker terminar e mostra o resultado')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Segundos de espera com --wait', '1500');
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

        $show = $input->getOption('show');
        if ($show !== null) {
            $job = $this->jobService->find($company, (int) $show);
            $output->writeln((string) json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $job === null ? Command::FAILURE : Command::SUCCESS;
        }

        $type = self::TYPES[(string) $input->getOption('type')] ?? null;
        if ($type === null) {
            $output->writeln('<error>Informe --type=preview ou --type=load.</error>');
            return Command::INVALID;
        }

        $job = $this->jobService->enqueue($company, $type);
        $output->writeln(sprintf('Job %d (%s): %s%s', $job['id'], $type, $job['state'], !empty($job['already_queued']) ? ' (já estava na fila)' : ''));
        if (!$input->getOption('wait')) {
            return Command::SUCCESS;
        }

        $deadline = time() + max(30, (int) $input->getOption('timeout'));
        while (time() < $deadline) {
            sleep(15);
            $this->entityManager->clear();
            $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
            $current = $company instanceof People ? $this->jobService->find($company, (int) $job['id']) : null;
            if ($current !== null && in_array($current['state'], ['done', 'error'], true)) {
                $output->writeln((string) json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return $current['state'] === 'done' ? Command::SUCCESS : Command::FAILURE;
            }
        }
        $output->writeln('<comment>Ainda não terminou; acompanhe com --show=' . $job['id'] . '.</comment>');

        return Command::FAILURE;
    }
}
