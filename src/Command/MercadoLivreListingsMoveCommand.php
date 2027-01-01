<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreProductMergeService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Moves the Mercado Livre listing links still held by merged duplicates to their main products (app-community#2343),
 * so the duplicates keep no MercadoLivre data and can be deleted. Always with --domain=<tenant domain>.
 *
 *   mercadolivre:listings:move-to-main --domain=erp.example.com --company=1 --dry-run   what would move
 *   mercadolivre:listings:move-to-main --domain=erp.example.com --company=1             moves (backup kept)
 *   mercadolivre:listings:move-to-main --domain=erp.example.com --company=1 --revert    undoes the last move
 *   mercadolivre:listings:move-to-main --domain=erp.example.com --company=1 --revert --file=123
 */
#[AsCommand(name: 'mercadolivre:listings:move-to-main', description: 'Move os anúncios do Mercado Livre dos produtos duplicados para o produto principal (com --dry-run e --revert).')]
class MercadoLivreListingsMoveCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivreProductMergeService $mergeService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:listings:move-to-main');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que seria movido')
            ->addOption('revert', null, InputOption::VALUE_NONE, 'Desfaz a última movimentação (ou a de --file)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'ID do arquivo de backup a desfazer')
            ->addOption('products', null, InputOption::VALUE_REQUIRED, 'Só estes produtos duplicados (IDs separados por vírgula)');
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

        if ($input->getOption('revert')) {
            $file = $input->getOption('file');
            $result = $this->mergeService->revertListingsMove($company, $file !== null ? (int) $file : null);
            $output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $result['success'] ? Command::SUCCESS : Command::FAILURE;
        }

        $only = array_values(array_filter(array_map('intval', explode(',', (string) $input->getOption('products')))));
        $result = $this->mergeService->moveListings($company, (bool) $input->getOption('dry-run'), $only);
        foreach ($result['moved'] as $row) {
            $output->writeln(sprintf(
                'Produto %d -> principal %d: anúncio %s, campos: %s',
                $row['product_id'],
                $row['main'],
                $row['item_id'],
                implode(', ', array_keys($row['fields']))
            ));
        }
        foreach ($result['skipped'] as $row) {
            $output->writeln(sprintf('<comment>Produto %d fica como está: %s</comment>', $row['product_id'], $row['skip']));
        }
        $output->writeln(sprintf(
            '%s: %d, ignorados: %d%s',
            $result['dry_run'] ? 'Seriam movidos' : 'Movidos',
            count($result['moved']),
            count($result['skipped']),
            isset($result['backup_file_id']) ? ', arquivo de backup: ' . $result['backup_file_id'] : ''
        ));

        return Command::SUCCESS;
    }
}
