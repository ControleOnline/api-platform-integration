<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Price range of the ERP → Mercado Livre pricing automation (api-platform-integration#237).
 *
 *   mercadolivre:pricing:sync --domain=<t> --company=1 --snapshot     current ML price of every auto-price listing → var/backups
 *   mercadolivre:pricing:sync --domain=<t> --company=1 --dry-run      what would be sent (live price, min, max, raises)
 *   mercadolivre:pricing:sync --domain=<t> --company=1                send now
 *   mercadolivre:pricing:sync --domain=<t> --company=1 --restore=<snapshot.json> [--dry-run]   revert
 */
#[AsCommand(name: 'mercadolivre:pricing:sync', description: 'Envia a faixa de preço do ERP à automação de preços do ML (com prévia, snapshot e reversão).')]
class MercadoLivrePricingSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivrePricingAutomationService $pricing,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:pricing:sync');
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
        return $this->handle($this->input, $this->output);
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que seria enviado (lê o preço atual no ML)')
            ->addOption('snapshot', null, InputOption::VALUE_NONE, 'Grava o preço atual (ML) de cada anúncio com preço automático')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Reverte a partir de um snapshot deste comando')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Máximo de produtos', '200')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do snapshot (padrão: var/backups)');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company (empresa existente).</error>');
            return Command::INVALID;
        }
        $dryRun = (bool) $input->getOption('dry-run');

        if ($input->getOption('snapshot')) {
            $rows = $this->pricing->snapshot($company);
            $dir = rtrim((string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups'), '/');
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $output->writeln('<error>Não consegui criar ' . $dir . '</error>');
                return Command::FAILURE;
            }
            $file = sprintf('%s/ml-pricing-snapshot-%s-c%d-%s.json', $dir, preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $input->getOption('domain')), (int) $company->getId(), date('Ymd-His'));
            file_put_contents($file, json_encode(['company' => (int) $company->getId(), 'created_at' => date('c'), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $output->writeln(json_encode([
                'file' => $file,
                'listings' => count($rows),
                'without_price' => count(array_filter($rows, static fn(array $r): bool => $r['price'] === null)),
                'with_automation' => count(array_filter($rows, static fn(array $r): bool => $r['automation'] !== null)),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        if ($file = $input->getOption('restore')) {
            $data = json_decode((string) @file_get_contents((string) $file), true);
            if (!is_array($data['rows'] ?? null)) {
                $output->writeln('<error>Snapshot inválido.</error>');
                return Command::FAILURE;
            }
            $output->writeln(json_encode($this->pricing->restore($company, $data['rows'], $dryRun), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $result = $this->pricing->syncCompany($company, null, max(1, (int) $input->getOption('limit')), $dryRun);
        $rows = $result['results'];
        $raises = array_values(array_filter($rows, static fn(array $r): bool => (bool) ($r['raises_price'] ?? false)));
        $below = array_values(array_filter($rows, static fn(array $r): bool => ($r['floor'] ?? false) && isset($r['live_price']) && $r['live_price'] !== null && $r['min_price'] < $r['live_price'] - 0.004));
        unset($result['results']);
        $result['listings'] = count($rows);
        $result['raises_price'] = count($raises);
        $result['floor_violations'] = count($below);
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $output->writeln('produto;anuncio;status;piso;preco_atual_ml;min;max;sobe;erro');
        foreach ($rows as $r) {
            $output->writeln(implode(';', [
                $r['product_id'], $r['item_id'], $r['status'], ($r['floor'] ?? false) ? 'sim' : 'não',
                isset($r['live_price']) && $r['live_price'] !== null ? number_format((float) $r['live_price'], 2, ',', '') : '',
                number_format((float) $r['min_price'], 2, ',', ''), number_format((float) $r['max_price'], 2, ',', ''),
                ($r['raises_price'] ?? false) ? 'sim' : 'não', (string) ($r['error'] ?? ''),
            ]));
        }

        return Command::SUCCESS;
    }
}
