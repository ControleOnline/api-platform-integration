<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\NcmRules;
use ControleOnline\Service\Fiscal\ProductNcmPropagationService;
use ControleOnline\Service\Fiscal\ProductNcmService;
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
 * NCM of the products (api-platform-integration#611).
 *
 *   products:ncm:sync --domain=erp.example.com --company=1                        dry run (default): report only
 *   products:ncm:sync --domain=erp.example.com --company=1 --source=purchase      only the purchase NF-e
 *   products:ncm:sync --domain=erp.example.com --company=1 --apply                writes the NCM of the products without one
 *   products:ncm:sync ... --propagate                                             after the sync, sends the ERP NCM to the channels (dry run unless --apply)
 *
 * Main source: purchase NF-e (supplier code in product_people or GTIN in product_barcode). Support: the NCM of the
 * Mercado Livre listing. When they differ the product goes to the review list and nothing is overwritten.
 */
#[AsCommand(name: 'products:ncm:sync', description: 'Preenche o NCM dos produtos pela NF-e de compra (e pelo Mercado Livre como apoio) e propaga aos canais (simulação, a menos que --apply).')]
class ProductsNcmSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductNcmService $ncm,
        private readonly ProductNcmPropagationService $propagation,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:ncm:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'purchase, ml ou all (padrão: all = nota primeiro, ML como apoio)', 'all')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só relata (é o padrão)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Grava o NCM nos produtos e, com --propagate, envia aos canais')
            ->addOption('propagate', null, InputOption::VALUE_NONE, 'Depois da sincronização, propaga o NCM do ERP aos canais')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'Limita a propagação a um canal (ex.: mercadolivre)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Máximo de anúncios do ML lidos')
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
        $input = $this->input;
        $output = $this->output;
        $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company com o ID da empresa.</error>');
            return Command::INVALID;
        }
        $apply = (bool) $input->getOption('apply');
        $source = match ((string) $input->getOption('source')) {
            'purchase' => NcmRules::SOURCE_PURCHASE,
            'ml' => NcmRules::SOURCE_ML,
            'all', '' => NcmRules::SOURCE_PURCHASE . ',' . NcmRules::SOURCE_ML,
            default => null,
        };
        if ($source === null) {
            $output->writeln('<error>--source deve ser purchase, ml ou all.</error>');
            return Command::INVALID;
        }
        $limit = $input->getOption('limit') !== null ? max(0, (int) $input->getOption('limit')) : null;

        $report = $this->ncm->sync($company, $source, $apply, $limit);
        $propagation = $input->getOption('propagate') ? $this->propagation->propagate($company, $input->getOption('channel') ?: null, $apply) : null;

        if ($input->getOption('json')) {
            // Lists carry only product id, SKU, title and NCM: no customer data.
            $output->writeln((string) json_encode(['sync' => $report, 'propagation' => $propagation], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $c = $report['counts'];
        $output->writeln(sprintf('%s | fonte=%s | produtos ativos=%d | notas de compra lidas=%d (itens %d) | anúncios ML lidos=%d',
            $report['dry_run'] ? 'SIMULAÇÃO' : 'APLICADO', $report['source'], $report['products'], $report['purchase_notes'], $report['purchase_items'], $report['ml_listings_read']));
        $output->writeln(sprintf('já com NCM=%d | preenchido pela nota=%d | preenchido pelo ML=%d | divergente (revisão)=%d | sem fonte=%d',
            $c[NcmRules::GROUP_ALREADY_SET], $c[NcmRules::GROUP_FILLED_PURCHASE], $c[NcmRules::GROUP_FILLED_ML], $c[NcmRules::GROUP_DIVERGENT], $c[NcmRules::GROUP_NO_SOURCE]));
        foreach ([NcmRules::GROUP_DIVERGENT, NcmRules::GROUP_FILLED_ML, NcmRules::GROUP_FILLED_PURCHASE, NcmRules::GROUP_NO_SOURCE] as $group) {
            foreach ($report['groups'][$group] as $row) {
                $output->writeln(sprintf('  [%s] #%d sku=%s nota=%s ml=%s anúncio=%s', $group, $row['product_id'], $row['sku'], $row['purchase'] ?? '-', $row['ml'] ?? '-', $row['listing'] ?? '-'));
            }
        }
        if ($propagation !== null) {
            foreach ($propagation['channels'] as $channel => $counts) {
                $output->writeln('propagação ' . $channel . ($propagation['dry_run'] ? ' (simulação)' : '') . ': ' . json_encode($counts));
            }
        }

        return Command::SUCCESS;
    }
}
