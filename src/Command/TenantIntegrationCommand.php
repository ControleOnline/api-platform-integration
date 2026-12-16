<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\Integration;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Exception;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

class TenantIntegrationCommand extends DefaultCommand
{
    protected $input;
    protected $output;
    protected $lock;

    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private IntegrationService $integrationService,
        private EntityManagerInterface $entityManager,
        private StatusService $statusService,
        private DomainService $domainService,
        private ContainerInterface $container,
        private ManagerRegistry $managerRegistry,
    ) {
        $this->skyNetService = $skyNetService;
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('tenant:integration:start');
    }


    protected function configure(): void
    {
        $this->setDescription('Query the integration table and process records with pending status');
    }

    protected function runCommand(): int
    {
        if (!$this->lock->acquire()) {
            $this->addLog('Outro processo ainda está em execução. Ignorando...');
            return Command::SUCCESS;
        }

        try {
            $this->addLog('Iniciando a verificação da fila de integração...');
            // Conversations whose run died in 'processing' (#131): the customer must still get an answer.
            try {
                $reopened = $this->integrationService->reopenStaleProcessing();
                if ($reopened > 0) {
                    $this->addLog(sprintf('Reabertas %d integrações presas em processamento.', $reopened));
                }
            } catch (Throwable $e) {
                $this->addLog('<error>Falha ao reabrir integrações presas: ' . $e->getMessage() . '</error>');
            }
            // Fallback: the webhook already dispatched each row to Messenger, so only the ones
            // still open after 2 minutes (worker down, lost message) are picked here.
            $integrations = $this->integrationService->getAllOpenIntegrations(1000, 120);

            foreach ($integrations as $integration)
                try {
                    $serviceName = 'ControleOnline\\Service\\' . $integration->getQueueName() . 'Service';
                    $this->addLog(sprintf('Iniciando o processamento do ID: %d - %s', $integration->getId(), $integration->getQueueName()));
                    $this->addLog('Service: ' . $serviceName);
                    $this->integrationService->executeIntegration($integration);
                } catch (Throwable $e) {
                    $this->addLog(sprintf('<error>Erro ao processar o ID: %d. Erro: %s</error>', $integration->getId(), $e->getMessage()));
                    $this->addLog($e->getLine());
                    $this->addLog($e->getFile());

                    if (!$this->entityManager->isOpen()) {
                        $this->managerRegistry->resetManager();
                        $this->entityManager = $this->managerRegistry->getManager();
                    }

                    try {
                        $statusError = $this->statusService->discoveryStatus('pending', 'error', 'integration');
                        $integration = $this->entityManager->find(Integration::class, $integration->getId());
                        if ($integration) {
                            $integration->incrementRetry();
                            $integration->setStatus($statusError);
                            $this->entityManager->persist($integration);
                            $this->entityManager->flush();
                        }
                    } catch (Throwable $persistError) {
                        $this->addLog(sprintf('<error>Erro ao salvar status de erro para ID %d: %s</error>', $integration->getId(), $persistError->getMessage()));
                    }
                }


            $this->addLog('Verificação da fila de integração concluída.');

            return Command::SUCCESS;
        } finally {
            if ($this->lock->isAcquired()) {
                $this->lock->release();
            }
        }
    }
}
