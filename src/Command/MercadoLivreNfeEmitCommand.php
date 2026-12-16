<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivre\MercadoLivreInvoiceService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Automatic sale NF-e of Mercado Livre orders (api-platform-integration#148). Always with --domain.
 *
 *   mercadolivre:nfe:emit --company=1 --order=72765 --dry-run        dados da nota, sem emitir (sem dados do comprador)
 *   mercadolivre:nfe:emit --company=1 --order=72765 --homologation   emite em homologação (não envia ao ML)
 *   mercadolivre:nfe:emit --company=1 --order=72765 [--force]        processa o envio agora (produção, com a emissão ligada)
 *   mercadolivre:nfe:emit --company=1 --pending                      todos os envios aguardando NF-e
 *   mercadolivre:nfe:emit --company=1 --list                          vendas aguardando NF-e (sem dados do comprador)
 *   mercadolivre:nfe:emit --company=1 --auto=on|off                   liga/desliga a emissão automática
 *   mercadolivre:nfe:emit --company=1 --faturador=<shipment id>      resumo da nota do Faturador do ML para esse envio
 *   mercadolivre:nfe:emit --company=1 --order=72765 --faturador=order  idem, pelo envio do pedido
 *   ... --faturador=order --sync-issuer [--apply]                     completa endereço/telefone/razão social pelo emitente do Faturador
 */
#[AsCommand(name: 'mercadolivre:nfe:emit', description: 'Emite a NF-e das vendas do Mercado Livre que aguardam nota e envia o XML ao envio (com --dry-run e --homologation).')]
class MercadoLivreNfeEmitCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly MercadoLivreInvoiceService $invoiceService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('mercadolivre:nfe:emit');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) conectada ao Mercado Livre')
            ->addOption('order', null, InputOption::VALUE_REQUIRED, 'ID do pedido no ERP')
            ->addOption('pending', null, InputOption::VALUE_NONE, 'Processa todos os envios aguardando NF-e')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Monta os dados da nota sem emitir')
            ->addOption('homologation', null, InputOption::VALUE_NONE, 'Emite no ambiente de homologação da SEFAZ (não envia ao ML)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignora a espera entre tentativas e o liga/desliga (só com --order)')
            ->addOption('sync-issuer', null, InputOption::VALUE_NONE, 'Com --faturador: completa endereço, telefone e razão social da empresa com o emitente do Faturador (só com --apply grava)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Grava as mudanças do --sync-issuer')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Lista as vendas que aguardam NF-e (sem dados do comprador)')
            ->addOption('auto', null, InputOption::VALUE_REQUIRED, 'Liga (on) ou desliga (off) a emissão automática da empresa')
            ->addOption('fiscal', null, InputOption::VALUE_REQUIRED, 'Mostra os dados fiscais que o ML devolve para este anúncio (MLB...)')
            ->addOption('faturador', null, InputOption::VALUE_REQUIRED, 'Resumo da nota emitida pelo Faturador do ML para este envio (ou "order" com --order)');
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
            $output->writeln('<error>Informe --company=<id da empresa>.</error>');
            return Command::INVALID;
        }
        $print = static fn (mixed $data) => $output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($input->getOption('auto') !== null) {
            $value = strtolower((string) $input->getOption('auto'));
            if (!in_array($value, ['on', 'off'], true)) {
                $output->writeln('<error>Use --auto=on ou --auto=off.</error>');
                return Command::INVALID;
            }
            $print(['enabled' => $this->invoiceService->setEnabled($company, $value === 'on')]);
            return Command::SUCCESS;
        }

        if ($input->getOption('list')) {
            $print(['enabled' => $this->invoiceService->isEnabled($company), 'pending' => $this->invoiceService->listPending($company)]);
            return Command::SUCCESS;
        }

        if ($input->getOption('fiscal')) {
            $print($this->invoiceService->inspectFiscal($company, (string) $input->getOption('fiscal')));
            return Command::SUCCESS;
        }

        if ($input->getOption('faturador')) {
            $shipmentId = (string) $input->getOption('faturador');
            if ($shipmentId === 'order') {
                $order = $this->entityManager->getRepository(Order::class)->find((int) $input->getOption('order'));
                $shipmentId = $order instanceof Order ? $this->invoiceService->shipmentId($order) : '';
                if ($shipmentId === '') {
                    $output->writeln('<error>Pedido sem envio do Mercado Livre.</error>');
                    return Command::FAILURE;
                }
            }
            if ($input->getOption('sync-issuer')) {
                $print($this->invoiceService->syncIssuer($company, $shipmentId, (bool) $input->getOption('apply')));
                return Command::SUCCESS;
            }
            $print($this->invoiceService->inspectFaturador($company, $shipmentId));
            return Command::SUCCESS;
        }

        if ($input->getOption('pending')) {
            $print($this->invoiceService->processPending($company));
            return Command::SUCCESS;
        }

        $order = $this->entityManager->getRepository(Order::class)->find((int) $input->getOption('order'));
        if (!$order instanceof Order || (int) $order->getProvider()?->getId() !== (int) $company->getId()) {
            $output->writeln('<error>Pedido não encontrado nesta empresa.</error>');
            return Command::FAILURE;
        }
        $homologation = (bool) $input->getOption('homologation');
        $dryRun = (bool) $input->getOption('dry-run');
        if (!$homologation && !$dryRun && !$input->getOption('force') && !$this->invoiceService->isEnabled($company)) {
            $output->writeln('<comment>Emissão automática desligada (mercadolivre-nfe-auto-emit). Use --force para emitir este pedido.</comment>');
            return Command::FAILURE;
        }

        $result = $this->invoiceService->processOrder($order, $company, [
            'homologation' => $homologation,
            'dry_run' => $dryRun,
            'force' => (bool) $input->getOption('force'),
        ]);
        unset($result['attempt']);
        $print($result);

        return in_array($result['status'] ?? '', ['authorized', 'uploaded', 'dry_run', 'external', 'faturador'], true) ? Command::SUCCESS : Command::FAILURE;
    }
}
