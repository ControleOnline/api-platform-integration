<?php

namespace ControleOnline\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

class TenantConsumeCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private IntegrationService $integrationService,
        private EntityManagerInterface $entityManager,
        private StatusService $statusService,
        private DomainService $domainService,
    ) {
        $this->skyNetService = $skyNetService;
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('tenant:messenger:consume');
    }

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addArgument('receivers', InputArgument::IS_ARRAY, 'Receivers (ex: async)')
            ->addOption('limit', 'l', InputOption::VALUE_OPTIONAL)
            ->addOption('failure-limit', 'f', InputOption::VALUE_OPTIONAL)
            ->addOption('memory-limit', 'm', InputOption::VALUE_OPTIONAL)
            ->addOption('time-limit', 't', InputOption::VALUE_OPTIONAL)
            ->addOption('sleep', null, InputOption::VALUE_OPTIONAL)
            ->addOption('bus', 'b', InputOption::VALUE_OPTIONAL)
            ->addOption('queues', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY)
            ->addOption('no-reset', null, InputOption::VALUE_NONE)
            ->addOption('all', null, InputOption::VALUE_NONE)
            ->addOption('exclude-receivers', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY)
            ->addOption('keepalive', null, InputOption::VALUE_OPTIONAL);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('domain')) {
            return parent::execute($input, $output);
        }

        $this->input = $input;
        $this->output = $output;

        $rotationLock = $this->lockFactory->createLock('tenant:messenger:consume');
        if (!$rotationLock->acquire()) {
            $this->addLog('Outro processo ainda está em execução. Ignorando...');
            return Command::SUCCESS;
        }

        try {
            // One process rotates through all tenants. A short Messenger
            // slice per tenant keeps the worker responsive without opening
            // one long-lived process (and DB connection) per tenant.
            // The cron only starts it again when it is gone, so it leaves
            // after a deploy and the next minute runs the new code.
            $deployStamp = self::deployStamp();
            while (true) {
                if (self::deployStamp() !== $deployStamp) {
                    $this->addLog('[tenant:messenger:consume] Nova versão instalada: encerrando para o cron reiniciar.');
                    break;
                }
                $tenants = $this->databaseSwitchService->getAllTenantDomains();
                if (!$tenants) {
                    usleep(250000);
                    continue;
                }

                $cycleStart = microtime(true);
                $consumed = 0;
                foreach ($tenants as $tenant) {
                    $domain = trim((string) ($tenant['app_host'] ?? ''));
                    if ($domain === '') {
                        continue;
                    }

                    try {
                        $_ENV['APP_DOMAIN'] = $domain;
                        $_SERVER['APP_DOMAIN'] = $domain;
                        putenv('APP_DOMAIN=' . $domain);
                        $this->databaseSwitchService->switchDatabaseByDomain($domain);
                        // Only tenants with something to do get a Messenger slice: a new WhatsApp message no
                        // longer waits for every other tenant's empty slice (api-community#512).
                        if (!$this->hasPendingMessages()) {
                            continue;
                        }
                        $consumed++;
                        $this->runCommand($domain);
                    } catch (\Throwable $exception) {
                        // One tenant with invalid credentials or an unavailable
                        // database must not stop every other tenant's queue.
                        $this->addLog(sprintf(
                            '[tenant:messenger:consume] Falha no tenant %s: %s',
                            $domain,
                            $exception->getMessage()
                        ));
                    } finally {
                        $this->entityManager->clear();
                        $connection = $this->entityManager->getConnection();
                        if (!$connection->isTransactionActive() && $connection->isConnected()) {
                            $connection->close();
                        }
                    }
                }
                $seconds = microtime(true) - $cycleStart;
                if ($seconds > 10) {
                    $this->addLog(sprintf('[tenant:messenger:consume] Ciclo de %.1f s (%d tenants, %d com mensagens).', $seconds, count($tenants), $consumed));
                }
                if ($consumed === 0) {
                    // Nothing anywhere: a short pause instead of a busy loop of queries.
                    usleep(500000);
                }
            }
        } finally {
            if ($rotationLock->isAcquired()) {
                $rotationLock->release();
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Whether the current tenant's Doctrine transport has a message to handle now: never delivered and due
     * (DelayStamp sets available_at), or delivered long ago by a worker that died (redelivered by Messenger).
     * When the check itself fails (another transport or table), the tenant is consumed as before.
     */
    private function hasPendingMessages(): bool
    {
        try {
            return (bool) $this->entityManager->getConnection()->fetchOne(
                'SELECT 1 FROM messenger_messages
                 WHERE (delivered_at IS NULL AND available_at <= UTC_TIMESTAMP())
                    OR delivered_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
                 LIMIT 1'
            );
        } catch (\Throwable) {
            return true;
        }
    }

    /** Changes on every composer install/update of the API (vendor/composer/installed.json). */
    public static function deployStamp(?string $vendorDir = null): ?string
    {
        $file = ($vendorDir ?? dirname(__DIR__, 4)) . '/composer/installed.json';
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }

        return filemtime($file) . ':' . filesize($file);
    }


    protected function runCommand(?string $tenantDomain = null): int
    {
        $domain = $tenantDomain ?: $this->input->getOption('domain');

        if (!$domain) {
            throw new \RuntimeException('Você deve informar --domain para consumir filas.');
        }

        // The central cron starts one worker per tenant. The lock must follow
        // that tenant, otherwise the first domain blocks all other consumers.
        $this->lock = $this->lockFactory->createLock(
            'tenant:messenger:consume:' . trim((string) $domain)
        );
        if (!$this->lock->acquire()) {
            $this->addLog('Outro processo ainda está em execução. Ignorando...');
            return Command::SUCCESS;
        }

        $receivers = $this->input->getArgument('receivers') ?: ['async'];

        $this->addLog(sprintf(
            '[tenant:messenger:consume] Iniciando worker | domain=%s | receivers=%s',
            $domain,
            implode(',', $receivers)
        ));

    // Pega o comando real do Messenger
        /** @var ConsumeMessagesCommand $consumeCommand */
        $consumeCommand = $this->getApplication()->find('messenger:consume');

        // Prepara as opções (mantém tudo que você já passa)
        $options = [
            'receivers' => $receivers,
            '--limit'            => $this->input->getOption('limit'),
            '--failure-limit'    => $this->input->getOption('failure-limit'),
            '--memory-limit'     => $this->input->getOption('memory-limit'),
            // The rotating worker must yield quickly even when the legacy
            // cron row still contains a long-lived time limit.
            '--time-limit'       => $tenantDomain !== null
                ? 2
                : $this->input->getOption('time-limit'),
            '--sleep'            => $this->input->getOption('sleep'),
            '--bus'              => $this->input->getOption('bus'),
            '--queues'           => $this->input->getOption('queues'),
            '--no-reset'         => $this->input->getOption('no-reset'),
            '--all'              => $this->input->getOption('all'),
            '--exclude-receivers' => $this->input->getOption('exclude-receivers'),
            '--keepalive'        => $this->input->getOption('keepalive'),
            '--verbose'          => $this->output->getVerbosity(), // importante para logs
        ];

        // Remove valores null/false/vazios
        $options = array_filter($options, fn($v) => $v !== null && $v !== false && $v !== []);

        $newInput = new ArrayInput($options);
        $newInput->setInteractive(false);

        // Executa o consumeCommand diretamente (mantém o mesmo Output)
        try {
            return $consumeCommand->run($newInput, $this->output);
        } finally {
            if ($this->lock->isAcquired()) {
                $this->lock->release();
            }
        }
    }
}
