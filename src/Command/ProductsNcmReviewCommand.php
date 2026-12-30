<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\NcmRules;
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
 * Review list of the product NCM (api-platform-integration#611): products where the purchase NF-e and the
 * Mercado Livre listing disagree. The operator approves the right NCM; it is stored with source "operator" and the
 * product leaves the review list, so products:ncm:propagate sends it to the channels.
 *
 *   products:ncm:review --domain=erp.example.com --company=1                                 lists the review list
 *   products:ncm:review --domain=erp.example.com --company=1 --product=10 --accept=nfe       simulates approving the NF-e side
 *   products:ncm:review --domain=erp.example.com --company=1 --product=10 --ncm=42029200 --apply
 */
#[AsCommand(name: 'products:ncm:review', description: 'Lista os produtos com NCM em revisão e grava o NCM aprovado pelo operador (simulação, a menos que --apply).')]
class ProductsNcmReviewCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductNcmService $ncm,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:ncm:review');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('product', null, InputOption::VALUE_REQUIRED, 'ID do produto em revisão a aprovar')
            ->addOption('ncm', null, InputOption::VALUE_REQUIRED, 'NCM aprovado (8 dígitos)')
            ->addOption('accept', null, InputOption::VALUE_REQUIRED, 'Aprova um dos lados da divergência: nfe ou ml')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só relata (é o padrão)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Grava o NCM aprovado e tira o produto da revisão')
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
        $accept = (string) $input->getOption('accept');
        if ($accept !== '' && !in_array($accept, ['nfe', 'ml'], true)) {
            $output->writeln('<error>--accept deve ser nfe ou ml.</error>');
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
        $companyId = (int) $company->getId();
        $productId = (int) $this->input->getOption('product');

        if ($productId <= 0) {
            return $this->printList($companyId);
        }

        $result = $this->ncm->approveReview(
            $companyId,
            $productId,
            $this->input->getOption('ncm') !== null ? (string) $this->input->getOption('ncm') : null,
            $this->input->getOption('accept') !== null ? (string) $this->input->getOption('accept') : null,
            (bool) $this->input->getOption('apply'),
        );
        if ($this->input->getOption('json')) {
            $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->output->writeln(sprintf('#%d %s %s %s', $productId, $result['status'], isset($result['ncm']) ? NcmRules::format($result['ncm']) : '', $result['message'] ?? ''));
            if ($result['status'] === 'approved') {
                $this->output->writeln('Para enviar aos canais: products:ncm:propagate --apply (ou a rotina products_ncm_propagate).');
            }
        }

        return in_array($result['status'], ['approved', 'would_approve'], true) ? Command::SUCCESS : Command::FAILURE;
    }

    private function printList(int $companyId): int
    {
        $products = [];
        foreach ($this->ncm->products($companyId) as $product) {
            $products[$product['id']] = $product;
        }
        $rows = [];
        foreach ($this->ncm->reviewList($companyId) as $id => $review) {
            $candidates = NcmRules::reviewCandidates($review);
            // Only product id, SKU, title and NCM: no customer data.
            $rows[] = ['product_id' => $id, 'sku' => $products[$id]['sku'] ?? '', 'product' => $products[$id]['product'] ?? '', 'nfe' => $candidates['nfe'], 'ml' => $candidates['ml']];
        }
        if ($this->input->getOption('json')) {
            $this->output->writeln((string) json_encode(['review' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }
        $this->output->writeln(sprintf('Em revisão: %d', count($rows)));
        foreach ($rows as $row) {
            $this->output->writeln(sprintf('  #%d sku=%s nota=%s ml=%s %s', $row['product_id'], $row['sku'], $row['nfe'] ?? '-', $row['ml'] ?? '-', $row['product']));
        }

        return Command::SUCCESS;
    }
}
