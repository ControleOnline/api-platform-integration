<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Lock\LockFactory;

/**
 * Guarda as credenciais do app Shopee Open Platform (api-platform-integration#352) sem passar pela linha de comando:
 *
 *   SHOPEE_PARTNER_ID=... SHOPEE_PARTNER_KEY=... shopee:partner:set --domain=erp.jaguncos.com.br --company=1
 *
 * O valor nunca é impresso; o comando só diz se gravou.
 */
#[AsCommand(name: 'shopee:partner:set', description: 'Grava o Partner ID e a Partner Key do app Shopee como config privada da empresa (lê de variáveis de ambiente, nunca imprime).')]
class ShopeePartnerSetCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeeConnectionStore $store,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('shopee:partner:set');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) dona da loja Shopee')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Só informa se as credenciais existem, sem gravar');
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
        if ($this->input->getOption('check')) {
            $this->output->writeln($this->store->hasPartnerCredentials($company) ? 'partner_credentials: configured' : 'partner_credentials: missing');
            return Command::SUCCESS;
        }
        $id = trim((string) (getenv('SHOPEE_PARTNER_ID') ?: ''));
        $key = trim((string) (getenv('SHOPEE_PARTNER_KEY') ?: ''));
        if (!ctype_digit($id) || strlen($key) < 16) {
            $this->output->writeln('<error>Defina SHOPEE_PARTNER_ID (número) e SHOPEE_PARTNER_KEY no ambiente.</error>');
            return Command::INVALID;
        }
        $this->store->storePartnerCredentials($company, $id, $key);
        $this->output->writeln('partner_credentials: saved');

        return Command::SUCCESS;
    }
}
