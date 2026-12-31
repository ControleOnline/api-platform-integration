<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\IntegrationPureHelpers;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Expires the ephemeral queues (Websocket, PushNotification) and the closed rows of
 * IntegrationPureHelpers::PROCESSED_QUEUE_NAMES. Ephemeral rows: the websocket server only delivers an event to
 * a device connected at that moment and deletes it on delivery, so rows for devices that never came back stay
 * "open" forever. Same rule as the maintenance routine cleanup_ephemeral_integrations, on demand, with a
 * dry run and a gzip JSON-lines backup of the rows before deleting them (api-platform-integration#212).
 *
 *   integration:ephemeral:cleanup --domain=erp.example.com --dry-run
 *   integration:ephemeral:cleanup --domain=erp.example.com --hours=24
 */
#[AsCommand(name: 'integration:ephemeral:cleanup', description: 'Expira as filas efêmeras (Websocket, PushNotification) mais antigas que N horas, com --dry-run e backup.')]
class EphemeralIntegrationCleanupCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly IntegrationService $integrationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly KernelInterface $kernel,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('integration:ephemeral:cleanup');
    }

    protected function configure(): void
    {
        $this
            ->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Idade minima, em horas, das linhas a expirar', '24')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'So conta, nao apaga')
            ->addOption('no-backup', null, InputOption::VALUE_NONE, 'Apaga sem gravar o backup em var/backups');
    }

    protected function runCommand(): int
    {
        $hours = max(1, (int) $this->input->getOption('hours'));
        $cutoff = new \DateTimeImmutable(sprintf('-%d hours', $hours));
        $connection = $this->entityManager->getConnection();
        $domain = (string) ($_ENV['APP_DOMAIN'] ?? '');
        $params = [
            'queueNames' => IntegrationPureHelpers::EPHEMERAL_QUEUE_NAMES,
            'processedQueueNames' => IntegrationPureHelpers::PROCESSED_QUEUE_NAMES,
            'cutoff' => $cutoff->format('Y-m-d H:i:s'),
        ];
        $types = ['queueNames' => ArrayParameterType::STRING, 'processedQueueNames' => ArrayParameterType::STRING];

        $rows = $connection->fetchAllAssociative(
            'SELECT queue_name, COUNT(*) AS total, SUM(' . IntegrationPureHelpers::EXPIRED_ROWS_SQL . ') AS expired,
                    MIN(created_at) AS oldest, MAX(created_at) AS newest
             FROM integration
             WHERE queue_name IN (:queueNames) OR queue_name IN (:processedQueueNames)
             GROUP BY queue_name',
            $params,
            $types
        );
        $expired = 0;
        foreach ($rows as $row) {
            $expired += (int) $row['expired'];
            $this->addLog(sprintf(
                '[integration:ephemeral:cleanup] domain=%s | queue=%s | total=%d | older_than_%dh=%d | oldest=%s | newest=%s',
                $domain,
                $row['queue_name'],
                (int) $row['total'],
                $hours,
                (int) $row['expired'],
                (string) $row['oldest'],
                (string) $row['newest']
            ));
        }

        if ($expired === 0 || (bool) $this->input->getOption('dry-run')) {
            $this->addLog(sprintf('[integration:ephemeral:cleanup] domain=%s | %s | to_delete=%d', $domain, $expired === 0 ? 'nothing to do' : 'dry-run', $expired));

            return Command::SUCCESS;
        }

        if (!(bool) $this->input->getOption('no-backup')) {
            $file = $this->backup($connection, $params, $types, $domain);
            $this->addLog(sprintf('[integration:ephemeral:cleanup] domain=%s | backup=%s', $domain, $file));
        }

        $result = $this->integrationService->cleanupExpiredEphemeralIntegrations($cutoff);
        $this->addLog(sprintf('[integration:ephemeral:cleanup] domain=%s | deleted=%d', $domain, (int) ($result['deletedTotal'] ?? 0)));

        return Command::SUCCESS;
    }

    private function backup($connection, array $params, array $types, string $domain): string
    {
        $dir = $this->kernel->getProjectDir() . '/var/backups';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }

        $file = sprintf('%s/integration-ephemeral-%s-%s.jsonl.gz', $dir, preg_replace('/[^a-z0-9.-]+/i', '_', $domain) ?: 'tenant', date('Ymd-His'));
        $gz = gzopen($file, 'wb9');
        if ($gz === false) {
            throw new \RuntimeException('Cannot write ' . $file);
        }

        try {
            $result = $connection->executeQuery(
                'SELECT * FROM integration WHERE ' . IntegrationPureHelpers::EXPIRED_ROWS_SQL . ' ORDER BY id',
                $params,
                $types
            );
            while (($row = $result->fetchAssociative()) !== false) {
                gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n");
            }
        } finally {
            gzclose($gz);
        }
        @chmod($file, 0600);

        return $file;
    }
}
