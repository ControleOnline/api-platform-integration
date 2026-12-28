<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\ShopeeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Lock\LockFactory;

/**
 * Link de autorização da loja Shopee (api-platform-integration#352). Só imprime o link; o login e o "autorizar" na Shopee
 * são do dono da loja. O link vale cerca de 5 minutos: gere só quando for abri-lo.
 *
 *   shopee:oauth:link --domain=erp.jaguncos.com.br --company=1
 */
#[AsCommand(name: 'shopee:oauth:link', description: 'Gera o link assinado para o vendedor autorizar a loja Shopee (vale poucos minutos; quem autoriza é o dono da loja).')]
class ShopeeOauthLinkCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeeService $shopeeService,
        private readonly ShopeeConnectionStore $store,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('shopee:oauth:link');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) dona da loja Shopee')
            ->addOption('api-base', null, InputOption::VALUE_REQUIRED, 'Host público da API que recebe o retorno da Shopee (cadastrado no app como redirect)', 'https://api.controleonline.com')
            ->addOption('return-url', null, InputOption::VALUE_REQUIRED, 'Para onde voltar depois de autorizar (precisa ser do domínio do tenant)');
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
        $domain = (string) $this->input->getOption('domain');
        if (!$this->store->hasPartnerCredentials($company)) {
            $this->output->writeln('<error>missing_partner_config: faltam OAUTH_SHOPEE_PARTNER_ID e OAUTH_SHOPEE_PARTNER_KEY (use shopee:partner:set).</error>');
            return Command::FAILURE;
        }
        $result = $this->shopeeService->buildAuthorizationPage(
            $company,
            (string) $this->input->getOption('api-base'),
            $this->input->getOption('return-url') ?: 'https://' . $domain . '/',
            $domain
        );
        if (empty($result['success'])) {
            $this->output->writeln('<error>' . ($result['error'] ?? 'authorization_failed') . '</error>');
            return Command::FAILURE;
        }
        // Printed straight to the console, never to the log: the link is short-lived but carries the app signature.
        $this->output->writeln('Abra o link logado na conta da loja e clique em autorizar (vale ~5 min):');
        $this->output->writeln((string) $result['authorization_url']);

        return Command::SUCCESS;
    }
}
