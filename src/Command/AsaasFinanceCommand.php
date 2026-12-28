<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Service\Asaas\AsaasFinanceService;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Read-only view of a company's Asaas account (api-platform-integration#599): balance, statement and bills.
 * Never pays anything and never prints the key.
 *
 *   asaas:finance --domain=<tenant> [--company=<id>] [--from=Y-m-d] [--to=Y-m-d]
 */
#[AsCommand(name: 'asaas:finance', description: 'Mostra saldo, extrato e contas pagas/agendadas da conta Asaas da empresa (só leitura).')]
class AsaasFinanceCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private readonly AsaasFinanceService $asaas,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('asaas:finance');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (padrão: a única com asaas-key no tenant)')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Início do extrato (Y-m-d)', date('Y-m-d', strtotime('-7 days')))
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Fim do extrato (Y-m-d)', date('Y-m-d'));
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
        $output = $this->output;
        $companyId = (int) $this->input->getOption('company');
        if ($companyId <= 0) {
            $configs = $this->entityManager->getRepository(Config::class)->findBy(['configKey' => 'asaas-key']);
            $output->writeln(sprintf('Empresas com asaas-key neste tenant: %s', implode(', ', array_map(static fn (Config $c) => (string) $c->getPeople()?->getId(), $configs)) ?: 'nenhuma'));
            if (count($configs) !== 1) {
                return count($configs) === 0 ? Command::FAILURE : Command::INVALID;
            }
            $company = $configs[0]->getPeople();
        } else {
            $company = $this->entityManager->getRepository(People::class)->find($companyId);
        }
        if (!$company instanceof People || !$this->asaas->hasKey($company)) {
            $output->writeln('<error>Empresa sem a chave do Asaas.</error>');
            return Command::FAILURE;
        }

        $output->writeln(sprintf('Empresa #%d %s', $company->getId(), $company->getName()));
        $output->writeln(sprintf('Saldo: R$ %s', number_format($this->asaas->balance($company), 2, ',', '.')));

        $from = (string) $this->input->getOption('from');
        $to = (string) $this->input->getOption('to');
        $in = $out = 0.0;
        $rows = $this->asaas->statement($company, $from, $to);
        foreach ($rows as $row) {
            $value = (float) ($row['value'] ?? 0);
            $value >= 0 ? $in += $value : $out += $value;
        }
        $output->writeln(sprintf('Extrato %s a %s: %d lançamentos | entradas R$ %s | saídas R$ %s', $from, $to, count($rows), number_format($in, 2, ',', '.'), number_format(-$out, 2, ',', '.')));
        $types = [];
        foreach ($rows as $row) {
            $types[(string) ($row['type'] ?? '?')] = ($types[(string) ($row['type'] ?? '?')] ?? 0) + 1;
        }
        foreach ($types as $type => $count) {
            $output->writeln(sprintf('  %s: %d', $type, $count));
        }

        $bills = $this->asaas->bills($company);
        $output->writeln(sprintf('Contas (pague contas) registradas no Asaas: %d', count($bills)));
        foreach (array_slice($bills, 0, 20) as $bill) {
            $output->writeln(sprintf('  %s | %s | venc. %s | R$ %s | %s', $bill['id'] ?? '-', $bill['status'] ?? '-', $bill['dueDate'] ?? '-', number_format((float) ($bill['value'] ?? 0), 2, ',', '.'), mb_substr((string) ($bill['description'] ?? ''), 0, 40)));
        }

        return Command::SUCCESS;
    }
}
