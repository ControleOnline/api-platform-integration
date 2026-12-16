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
 * Merges the ERP products whose Mercado Livre listings share a user product (api-platform-integration#206).
 * Always with --domain=<tenant domain>.
 *
 *   mercadolivre:products:merge-duplicates --domain=erp.example.com --company=1 --dry-run   groups and counts only
 *   mercadolivre:products:merge-duplicates --domain=erp.example.com --company=1             merges (backup kept)
 *   mercadolivre:products:merge-duplicates --domain=erp.example.com --company=1 --revert    undoes the last merge
 *   mercadolivre:products:merge-duplicates --domain=erp.example.com --company=1 --history   merges done so far
 *
 * Running it again only merges what is not merged yet.
 */
#[AsCommand(name: 'mercadolivre:products:merge-duplicates', description: 'Unifica os produtos do ERP cujos anúncios do Mercado Livre são do mesmo user product (com --dry-run e --revert).')]
class MercadoLivreMergeDuplicatesCommand extends DefaultCommand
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
        parent::__construct('mercadolivre:products:merge-duplicates');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra os grupos e o que seria reapontado')
            ->addOption('revert', null, InputOption::VALUE_NONE, 'Desfaz a última unificação (ou a de --file)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'ID do arquivo de backup a desfazer')
            ->addOption('history', null, InputOption::VALUE_NONE, 'Lista as unificações feitas')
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
        $json = (bool) $input->getOption('json');

        if ($input->getOption('history')) {
            return $this->print($output, ['runs' => $this->mergeService->history($company)], true);
        }

        if ($input->getOption('revert')) {
            $file = $input->getOption('file');
            $result = $this->mergeService->revert($company, $file !== null ? (int) $file : null);
            return $this->print($output, $result, $json) ?: ($result['success'] ? Command::SUCCESS : Command::FAILURE);
        }

        $plan = $this->mergeService->plan($company);
        if (empty($plan['success'])) {
            $output->writeln(sprintf('<error>Falhou: %s</error>', $plan['error'] ?? 'erro'));
            return Command::FAILURE;
        }

        if ($input->getOption('dry-run')) {
            if ($json) {
                return $this->print($output, $plan, true);
            }
            foreach ($plan['groups'] as $group) {
                $output->writeln(sprintf(
                    'Principal %d (%d pedidos) <- %s',
                    $group['main']['product_id'],
                    $group['main']['orders'],
                    implode(', ', array_map(
                        static fn (array $d): string => sprintf('%d (%d pedidos, %d itens, %d estoques)', $d['product_id'], $d['orders'], $d['order_items'], $d['stock_rows']),
                        $group['duplicates']
                    ))
                ));
            }
            foreach ($plan['warnings'] as $warning) {
                $output->writeln('<comment>' . $warning . '</comment>');
            }
            $output->writeln('Totais: ' . json_encode($plan['totals']));
            return Command::SUCCESS;
        }

        if ($plan['warnings'] !== []) {
            foreach ($plan['warnings'] as $warning) {
                $output->writeln('<comment>' . $warning . '</comment>');
            }
        }
        $result = $this->mergeService->merge($company, $plan);

        return $this->print($output, $result, $json) ?: ($result['success'] ? Command::SUCCESS : Command::FAILURE);
    }

    private function print(OutputInterface $output, array $data, bool $json): int
    {
        $output->writeln($json
            ? (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return 0;
    }
}
