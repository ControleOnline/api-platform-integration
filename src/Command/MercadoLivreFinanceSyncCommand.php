<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderFinanceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Backfill and maintenance of the Mercado Livre financial entries (ControleOnline/api-platform-integration#173).
 *
 * Always with --domain=<tenant domain> (it refuses to walk every tenant).
 *
 *   mercadolivre:finance:sync --company=1 --all            every ML sale of the company
 *   mercadolivre:finance:sync --company=1                  only new/changed/awaiting release
 *   mercadolivre:finance:sync --company=1 --order=73247    one ERP order
 *   mercadolivre:finance:sync --company=1 --billing=13     monthly billing charges of the last 13 periods
 *   mercadolivre:finance:sync --company=1 --purge          removes every entry created here (undo)
 */
#[AsCommand(name: 'mercadolivre:finance:sync', description: 'Lança no financeiro as vendas, tarifas, frete, impostos, estornos e cobranças mensais do Mercado Livre.')]
class MercadoLivreFinanceSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivreOrderFinanceService $financeService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:finance:sync');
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
        return $this->sync($this->input, $this->output);
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('order', null, InputOption::VALUE_REQUIRED, 'ID do pedido no ERP')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Todos os pedidos ML da empresa, não só os novos/alterados')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Só pedidos a partir desta data (Y-m-d)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Máximo de pedidos', '0')
            ->addOption('billing', null, InputOption::VALUE_REQUIRED, 'Também lança a fatura dos últimos N períodos mensais', '0')
            ->addOption('skip-orders', null, InputOption::VALUE_NONE, 'Não processa pedidos (só a fatura)')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Remove todos os lançamentos criados por esta rotina')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída em JSON (uma linha por pedido)');
    }

    private function sync(InputInterface $input, OutputInterface $output): int
    {
        $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company com o ID da empresa.</error>');
            return Command::INVALID;
        }

        return (int) $this->financeService->runAsProviderAdmin($company, function () use ($company, $input, $output): int {
            if ($input->getOption('purge')) {
                $output->writeln(sprintf('Removidos %d lançamentos ml_finance.', $this->financeService->purge($company)));
                return Command::SUCCESS;
            }

            $json = (bool) $input->getOption('json');
            $totals = ['orders' => 0, 'failed' => 0, 'divergent' => 0, 'by_category' => []];
            if (!$input->getOption('skip-orders')) {
                $orderOption = trim((string) $input->getOption('order'));
                $ids = $orderOption !== ''
                    ? [(int) $orderOption]
                    : $this->financeService->findOrdersToSync(
                        $company,
                        (bool) $input->getOption('all'),
                        $input->getOption('since') ?: null,
                        (int) $input->getOption('limit')
                    );
                $output->writeln(sprintf('Pedidos a processar: %d', count($ids)));

                foreach ($ids as $id) {
                    $order = $this->financeService->findOrder($id);
                    if (!$order instanceof Order) {
                        continue;
                    }
                    try {
                        $result = $this->financeService->syncOrder($order);
                    } catch (\Throwable $exception) {
                        $result = ['order_id' => $id, 'error' => $exception->getMessage()];
                    }
                    if (isset($result['error'])) {
                        $totals['failed']++;
                    } else {
                        $totals['orders']++;
                    }
                    foreach ((array) ($result['entries'] ?? []) as $entry) {
                        $sign = $entry['kind'] === 'receivable' ? 1 : -1;
                        $totals['by_category'][$entry['category']] = round(($totals['by_category'][$entry['category']] ?? 0) + $sign * $entry['amount'], 2);
                    }
                    foreach ((array) ($result['reconciliation'] ?? []) as $reconciliation) {
                        if (abs((float) ($reconciliation['difference'] ?? 0)) > 0.01) {
                            $totals['divergent']++;
                        }
                    }
                    if ($json) {
                        $output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE));
                    }
                }
            }

            $periods = (int) $input->getOption('billing');
            if ($periods > 0) {
                $billing = $this->financeService->syncBilling($company, $periods);
                $output->writeln('Fatura: ' . json_encode($billing, JSON_UNESCAPED_UNICODE));
            }

            $output->writeln('Resumo: ' . json_encode($totals, JSON_UNESCAPED_UNICODE));

            return $totals['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
        });
    }
}
