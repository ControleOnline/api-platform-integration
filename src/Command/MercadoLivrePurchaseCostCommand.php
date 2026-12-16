<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivrePurchaseCostService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Real cost from the purchases made on Mercado Livre (api-platform-integration#280).
 *
 *   mercadolivre:purchases:cost --domain=<t> --company=1 --dry-run [--months=12]   purchases, matches, review, before/after
 *   mercadolivre:purchases:cost --domain=<t> --company=1                           apply (backup in var/backups)
 *   mercadolivre:purchases:cost --domain=<t> --company=1 --restore=<backup.json>   revert
 */
#[AsCommand(name: 'mercadolivre:purchases:cost', description: 'Custo real dos produtos pelas compras feitas na conta do Mercado Livre (prévia, backup e reversão).')]
class MercadoLivrePurchaseCostCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivrePurchaseCostService $service,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:purchases:cost');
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
            ->addOption('months', null, InputOption::VALUE_REQUIRED, 'Meses de compras (o ML guarda 12)', '12')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra compras, casamentos, revisão e o antes/depois')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Reverte a partir de um backup deste comando')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup (padrão: var/backups)');
    }

    private function handle(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        if ($file = $input->getOption('restore')) {
            $output->writeln(json_encode($this->service->restore((string) $file, $dryRun), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }
        $company = $this->entityManager->getRepository(People::class)->find((int) $input->getOption('company'));
        if (!$company instanceof People) {
            $output->writeln('<error>Informe --company (empresa existente).</error>');
            return Command::INVALID;
        }
        $plan = $this->service->plan($company, (int) $input->getOption('months'));
        $result = ['purchases' => $plan['purchases'], 'matched_lines' => count($plan['matched']), 'review_lines' => count($plan['review']), 'unmatched_lines' => $plan['unmatched'],
            'products' => count($plan['plan']), 'set' => count(array_filter($plan['plan'], static fn (array $r): bool => $r['action'] === 'set')),
            'keep_real' => count(array_filter($plan['plan'], static fn (array $r): bool => $r['action'] === 'keep_real')), 'dry_run' => $dryRun, 'rule' => 'compra mais recente: (preço × qtd + frete rateado) / qtd'];
        if (!$dryRun) {
            $result += $this->service->apply((int) $company->getId(), $plan['plan'], rtrim((string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups'), '/'));
        }
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $num = static fn ($v): string => $v === null ? '' : number_format((float) $v, 2, ',', '');
        $output->writeln('PLANO;produto;nome;pedido;data;casou_por;qtd;preco_un;frete_pedido;custo_antes;antes_estimado;custo_novo;acao');
        foreach ($plan['plan'] as $r) {
            $output->writeln(implode(';', ['PLANO', $r['product_id'], str_replace(';', ',', $r['product']), $r['order_id'], $r['date'], $r['by'], $r['quantity'], $num($r['unit_price']), $num($r['order_shipping']), $num($r['previous_cost']), $r['previous_estimated'] ? 'sim' : 'não', $num($r['cost']), $r['action']]));
        }
        $output->writeln('REVISAO;pedido;data;anuncio_comprado;titulo;variacao;qtd;custo_un;produto_sugerido;score;motivo');
        foreach ($plan['review'] as $r) {
            $output->writeln(implode(';', ['REVISAO', $r['order_id'], substr($r['date'], 0, 10), $r['item_id'], str_replace(';', ',', $r['title']), str_replace(';', ',', $r['variation']), $r['quantity'], $num($r['unit_cost']), str_replace(';', ',', (string) ($r['product_id'] ?? '') . ' ' . $r['product']), $r['score'], $r['by']]));
        }

        return Command::SUCCESS;
    }
}
