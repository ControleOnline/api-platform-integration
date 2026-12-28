<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use ControleOnline\Service\Shopee\ShopeePublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Lock\LockFactory;

/**
 * Publicação de produtos na Shopee (api-platform-integration#352). Título, descrição, fotos, peso/medidas e atributos vêm do anúncio
 * do Mercado Livre; preço e estoque vêm do ERP (depósito de venda, nunca o Full).
 *
 *   shopee:publish --domain=erp.jaguncos.com.br --company=1 --dry-run --limit=50
 *   shopee:publish --domain=erp.jaguncos.com.br --company=1 --limit=1            piloto: publica 1 produto
 *   shopee:publish --domain=erp.jaguncos.com.br --company=1 --sku=MLMLB123 --category=100123
 */
#[AsCommand(name: 'shopee:publish', description: 'Publica na Shopee os produtos ativos do ERP que já estão no Mercado Livre, com o estoque do galpão (--dry-run só valida).')]
class ShopeePublishCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeePublisher $publisher,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('shopee:publish');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) dona da loja Shopee')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Monta e valida tudo, sem publicar nem gravar nada')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Quantos produtos processar (padrão 1: piloto)', '1')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Só estes SKUs do ERP')
            ->addOption('markup', null, InputOption::VALUE_REQUIRED, 'Percentual somado ao preço do ERP (taxas da Shopee)', '0')
            ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Força a categoria Shopee (senão usa a recomendada pelo título)')
            ->addOption('allow-below-cost', null, InputOption::VALUE_NONE, 'Publica mesmo se o líquido depois das taxas não cobrir o custo')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída em JSON');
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
        $result = $this->publisher->run($company, (bool) $this->input->getOption('dry-run'), [
            'limit' => (int) $this->input->getOption('limit'),
            'skus' => (array) $this->input->getOption('sku'),
            'markup' => (float) $this->input->getOption('markup'),
            'category_id' => (int) $this->input->getOption('category'),
            'allow_below_cost' => (bool) $this->input->getOption('allow-below-cost'),
        ]);
        if ($this->input->getOption('json')) {
            $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return !empty($result['success']) ? Command::SUCCESS : Command::FAILURE;
        }
        $this->output->writeln(sprintf(
            '%s | loja conectada: %s | depósito de origem: %s | candidatos: %d',
            $result['dry_run'] ? 'DRY-RUN' : 'PUBLICAÇÃO', $result['connected'] ? 'sim' : 'não', $result['source_inventory'] ?? '-', $result['candidates']
        ));
        if (!empty($result['error'])) {
            $this->output->writeln('<error>' . $result['error'] . '</error>');
        }
        foreach ($result['rows'] as $row) {
            $this->output->writeln(sprintf(
                '#%d %s | estoque %d | R$ %s | %s%s%s',
                $row['product_id'], $row['sku'], $row['stock'], $row['price'] ?? '-', $row['status'],
                !empty($row['blocked']) ? ' | ' . implode(', ', $row['blocked']) : '',
                isset($row['item_id']) ? ' | item ' . $row['item_id'] : ''
            ));
        }

        return !empty($result['success']) ? Command::SUCCESS : Command::FAILURE;
    }
}
