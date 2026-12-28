<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeOrderOperations;
use ControleOnline\Service\Shopee\ShopeeStockPolicy;
use ControleOnline\Service\Shopee\ShopeeStockSync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Lock\LockFactory;

/**
 * Um ciclo da Shopee (api-platform-integration#352), o mesmo da rotina shopee_sync.
 *
 *   shopee:sync --domain=erp.jaguncos.com.br --company=1 --stock-only --dry-run
 */
#[AsCommand(name: 'shopee:sync', description: 'Importa os pedidos da Shopee (baixa o estoque do galpão) e envia o estoque do ERP à loja.')]
class ShopeeSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeOrderOperations $orders,
        private readonly ShopeeStockSync $stockSync,
        private readonly ShopeeStockPolicy $policy,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('shopee:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) dona da loja Shopee')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que o estoque mudaria (não importa pedidos)')
            ->addOption('stock-only', null, InputOption::VALUE_NONE, 'Só o estoque')
            ->addOption('orders-only', null, InputOption::VALUE_NONE, 'Só os pedidos')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Janela de pedidos em dias', '3');
    }

    protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    private function company(): ?People
    {
        $company = $this->entityManager->getRepository(People::class)->find((int) $this->input->getOption('company'));
        if (!$company instanceof People) {
            $this->output->writeln('<error>Informe --company com o ID da empresa.</error>');
        }

        return $company instanceof People ? $company : null;
    }

    protected function runCommand(): int
    {
        $company = $this->company();
        if ($company === null) {
            return Command::INVALID;
        }
        if (!$this->store->isConnected($company)) {
            $this->output->writeln('<error>not_connected: a loja ainda não foi autorizada (shopee:oauth:link).</error>');
            return Command::FAILURE;
        }
        $dry = (bool) $this->input->getOption('dry-run');
        $out = [];
        if (!$dry && !$this->input->getOption('stock-only')) {
            $out['orders'] = $this->orders->importOrders($company, date(DATE_ATOM, strtotime('-' . max(1, (int) $this->input->getOption('days')) . ' days')), 100);
            unset($out['orders']['orders']);
        }
        if (!$this->input->getOption('orders-only')) {
            // A dry run always shows what would change; a real push needs the ERP to be the stock master.
            $out['stock'] = $dry || $this->policy->isErpMaster($company)
                ? $this->stockSync->syncStock($company, [], 500, $dry)
                : ['skipped' => 'stock_master_is_marketplace'];
        }
        $this->output->writeln((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
