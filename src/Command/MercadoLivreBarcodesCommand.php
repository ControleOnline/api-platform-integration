<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreListingStore;
use ControleOnline\Service\MercadoLivre\MercadoLivreProductMergeService;
use ControleOnline\Service\Picking\PickingRules;
use ControleOnline\Service\Picking\ProductBarcodeService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports the GTIN (EAN/UPC) of the company's Mercado Livre listings, and of each variation, into the
 * product barcodes used by the picking display (api-platform-integration#274). New listings get theirs
 * on import; this command fills the ones imported before and reports the coverage.
 *
 *   mercadolivre:products:barcodes --domain=erp.example.com --company=1 --dry-run   counts only
 *   mercadolivre:products:barcodes --domain=erp.example.com --company=1             stores the codes
 */
#[AsCommand(name: 'mercadolivre:products:barcodes', description: 'Importa o GTIN/EAN dos anúncios do Mercado Livre (e das variações) para os códigos de barras dos produtos (com --dry-run).')]
class MercadoLivreBarcodesCommand extends DefaultCommand
{
    private const CONTEXT = 'mercadolivre';

    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly MercadoLivreProductMergeService $productMerge,
        private readonly ProductBarcodeService $barcodes,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:products:barcodes');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só conta, sem gravar')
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
        $dryRun = (bool) $input->getOption('dry-run');

        $links = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT DISTINCT de.entity_id AS product_id, de.data_value AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product' AND p.company_id = :company
              ORDER BY de.entity_id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId()]
        );

        $links = (new MercadoLivreListingStore($this->entityManager))->withAdditional($links, (int) $company->getId());

        $before = $this->barcodes->coverage($company);
        $report = ['listings' => count($links), 'read' => 0, 'failed' => 0, 'listings_with_gtin' => 0, 'variation_codes' => 0, 'codes' => 0, 'products_with_gtin' => []];
        foreach ($links as $link) {
            $item = $this->mercadoLivreClient->requestApi('GET', '/items/' . rawurlencode((string) $link['item_id']) . '?include_attributes=all', [], $company);
            if (!is_array($item) || !isset($item['id'])) {
                $report['failed']++;
                continue;
            }
            $report['read']++;
            $codes = PickingRules::mercadoLivreGtins($item);
            if ($codes === []) {
                continue;
            }
            $productId = $this->productMerge->canonicalProductId((int) $link['product_id']);
            $report['listings_with_gtin']++;
            $report['codes'] += count($codes);
            $report['variation_codes'] += count(array_filter($codes, static fn (array $row): bool => $row['variation_id'] !== ''));
            $report['products_with_gtin'][$productId] = true;
            if (!$dryRun) {
                $this->barcodes->syncMercadoLivreItem($productId, $item);
            }
        }

        $linkedProducts = array_values(array_unique(array_map(fn (array $l): int => $this->productMerge->canonicalProductId((int) $l['product_id']), $links)));
        $report['products_with_gtin'] = count($report['products_with_gtin']);
        $report['linked_products'] = count($linkedProducts);
        $report['before'] = $before;
        $report['after'] = $dryRun ? null : $this->barcodes->coverage($company);
        $report['dry_run'] = $dryRun;

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            'Anúncios ligados: %d (lidos %d, falharam %d) · com GTIN: %d · códigos: %d (%d de variações)',
            $report['listings'], $report['read'], $report['failed'], $report['listings_with_gtin'], $report['codes'], $report['variation_codes']
        ));
        $output->writeln(sprintf(
            'Produtos ligados ao ML: %d · com GTIN no anúncio: %d · produtos da empresa com código antes: %d de %d%s',
            $report['linked_products'], $report['products_with_gtin'], $before['with_barcode'], $before['products'],
            $report['after'] !== null ? sprintf(' · depois: %d de %d', $report['after']['with_barcode'], $report['after']['products']) : ' (dry-run, nada gravado)'
        ));

        return Command::SUCCESS;
    }
}
