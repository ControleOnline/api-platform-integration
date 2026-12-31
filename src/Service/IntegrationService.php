<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Message\SendIntegrationMessage;
use ControleOnline\Service\Marketplace\MarketplaceIntegrationHandlerInterface;
use ControleOnline\Service\Marketplace\MarketplaceProviderRegistry;
use ControleOnline\Service\Doctrine\DoctrinePersistRetryHelper;
use ControleOnline\Service\RealtimeFirebase\RealtimeChannel;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebasePublisher;
use ControleOnline\Service\WebhookWorker\WebhookIntegrationScope;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\RealtimeBatch;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

class IntegrationService
{
    private const MAX_RETRIES = 3;
    private const RETRY_DELAY_MS = 60000;

    /** Queues fed by webhooks: once the row is here the event no longer exists in Firebase. */
    public const EXECUTION_DONE = 'done';
    public const EXECUTION_RETRY = 'retry';
    public const EXECUTION_FAILED = 'failed';
    public const EXECUTION_BUSY = 'busy';

    private const WEBHOOK_QUEUES = ['iFood', 'Food99', 'Uber', 'Asaas', 'ClickSign', 'WhatsApp', 'WhatsAppCloud', 'WebhookCapture'];

    /**
     * Webhooks do not depend on any cron: these messages, sent in the same transaction as the immediate one, are the
     * reserve when that one is lost (deploy, server restart). A row already finished ignores them. The last one ends as error, visible, a row that keeps killing its process.
     */
    private const WEBHOOK_RESUME_DELAYS_MS = [180_000, 1_200_000, 7_200_000];

    private $lock;
    private DoctrinePersistRetryHelper $persistRetryHelper;
    private IntegrationExecutionLock $executionLock;
    private IntegrationLogSupport $logSupport;
    private IntegrationMarketplaceFinancialGuard $marketplaceFinancialGuard;

    public function __construct(
        private EntityManagerInterface $manager,
        private ManagerRegistry $managerRegistry,
        private Security $security,
        private StatusService $statusService,
        private LockFactory $lockFactory,
        private ContainerInterface $container,
        private MessageBusInterface $bus,
        private ?LoggerService $loggerService = null,
        private ?MarketplaceProviderRegistry $marketplaceProviderRegistry = null,
        private ?RealtimeFirebasePublisher $realtimeFirebase = null,
    ) {
        $this->lock = $this->lockFactory->createLock('integration:start');
        $this->persistRetryHelper = new DoctrinePersistRetryHelper(
            $this->manager,
            $this->managerRegistry,
            $this->loggerService,
        );
        $this->executionLock = new IntegrationExecutionLock($this->manager);
        $this->logSupport = new IntegrationLogSupport($this->loggerService);
        $this->marketplaceFinancialGuard = new IntegrationMarketplaceFinancialGuard();
    }

    private function getManager(): EntityManagerInterface
    {
        $manager = $this->persistRetryHelper->getManager();
        $this->manager = $manager;
        $this->executionLock->setManager($manager);
        return $manager;
    }

    private function persistAndFlushWithRetry(object $entity): EntityManagerInterface
    {
        $manager = $this->persistRetryHelper->persistAndFlushWithRetry($entity);
        $this->manager = $manager;
        $this->executionLock->setManager($manager);
        return $manager;
    }

    /**
     * Persist the integration and its Messenger envelope atomically.
     * The Doctrine transport uses this same connection, so a failed dispatch
     * rolls back the integration as well.
     */
    private function persistAndDispatch(Integration $integration): void
    {
        $manager = $this->getManager();
        $connection = $manager->getConnection();
        $connection->beginTransaction();

        try {
            $manager->persist($integration);
            $manager->flush();

            $integrationId = $integration->getId();
            if ($integrationId === null) {
                throw new \RuntimeException('Integration ID was not generated before Messenger dispatch.');
            }

            $this->bus->dispatch(new SendIntegrationMessage($integrationId));
            if (self::isWebhookQueue($integration)) {
                $last = count(self::WEBHOOK_RESUME_DELAYS_MS) - 1;
                foreach (self::WEBHOOK_RESUME_DELAYS_MS as $index => $delay) {
                    $this->bus->dispatch(new SendIntegrationMessage($integrationId, $index === $last), [new DelayStamp($delay)]);
                }
            }
            $connection->commit();
            if (self::isWebhookQueue($integration)) {
                WebhookIntegrationScope::record((int) $integrationId);
            }
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    private static function isWebhookQueue(Integration $integration): bool
    {
        return in_array((string) $integration->getQueueName(), self::WEBHOOK_QUEUES, true);
    }

    private function reloadIntegration(int $integrationId): ?Integration
    {
        $manager = $this->getManager();
        $integration = $manager->getRepository(Integration::class)->find($integrationId);

        return $integration instanceof Integration ? $integration : null;
    }

    private function acquireIntegrationExecutionLock(int $integrationId): bool
    {
        $this->getManager();
        return $this->executionLock->acquire($integrationId);
    }

    private function releaseIntegrationExecutionLock(int $integrationId): void
    {
        $this->getManager();
        $this->executionLock->release($integrationId);
    }

    private function claimIntegrationForProcessing(int $integrationId, bool $lastResume = false): ?Integration
    {
        $integration = $this->reloadIntegration($integrationId);
        if (!$integration instanceof Integration) {
            return null;
        }

        $status = $integration->getStatus();
        $statusName = strtolower(trim((string) ($status?->getStatus() ?? '')));
        $realStatus = strtolower(trim((string) ($status?->getRealStatus() ?? '')));
        // The caller holds the execution lock, which is released when a process dies: a webhook row still in
        // "processing" here was interrupted. It runs again without using a retry.
        $interrupted = ($statusName === 'processing' || $realStatus === 'processing')
            && self::isWebhookQueue($integration) && $this->isWithinResumePeriod($integrationId);
        if ($interrupted && $lastResume) {
            $this->setError($integration);

            return null;
        }
        if (!$interrupted && ($statusName !== 'open' || $realStatus !== 'open')) {
            return null;
        }

        $integration->setStatus($this->statusService->discoveryStatus('pending', 'processing', 'integration'));
        $manager = $this->getManager();
        $manager->persist($integration);
        $manager->flush();

        return $integration;
    }

    /**
     * Open integrations for the fallback worker. Every row is also dispatched to Messenger when it is
     * created, so $olderThanSeconds leaves the fresh ones to that immediate path.
     */
    public function getAllOpenIntegrations($limit = 100, int $olderThanSeconds = 0): array
    {
        $manager = $this->getManager();
        $status = $this->statusService->discoveryStatus('open', 'open', 'integration');

        $queryBuilder = $manager->getRepository(Integration::class)->createQueryBuilder('i')
            ->andWhere('i.queueName NOT IN (:queueNames)')
            ->andWhere('i.status = :status')
            ->setParameter('queueNames', ['Websocket'])
            ->setParameter('status', $status)
            ->orderBy('i.id', 'ASC')
            ->setMaxResults($limit);

        if ($olderThanSeconds > 0) {
            // created_at is filled by the database and not mapped on the entity.
            $ids = $manager->getConnection()->fetchFirstColumn(
                'SELECT id FROM integration WHERE queue_status_id = :status AND queue_name <> :websocket
                 AND created_at <= DATE_SUB(NOW(), INTERVAL ' . $olderThanSeconds . ' SECOND)
                 ORDER BY id LIMIT ' . max(1, (int) $limit),
                ['status' => $status->getId(), 'websocket' => 'Websocket'],
            );
            if ($ids === []) {
                return [];
            }
            $queryBuilder->andWhere('i.id IN (:ids)')->setParameter('ids', array_map('intval', $ids));
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Rows left in pending/processing by a process that died mid-run (api-platform-integration#131): back to open,
     * counting one retry, so the fallback worker runs them again. Only queues whose handlers are idempotent.
     *
     * @param list<string> $queues
     * @return int rows reopened
     */
    public function reopenStaleProcessing(array $queues = ['McpChat'], int $olderThanSeconds = 900): int
    {
        if ($queues === []) {
            return 0;
        }
        $manager = $this->getManager();
        $processing = $this->statusService->discoveryStatus('pending', 'processing', 'integration');
        $open = $this->statusService->discoveryStatus('open', 'open', 'integration');
        $connection = $manager->getConnection();
        $placeholders = implode(',', array_fill(0, count($queues), '?'));

        // created_at is filled by the database and not mapped on the entity.
        return (int) $connection->executeStatement(
            'UPDATE integration SET queue_status_id = ?, retry = retry + 1
             WHERE queue_status_id = ? AND queue_name IN (' . $placeholders . ') AND retry < ?
             AND created_at <= DATE_SUB(NOW(), INTERVAL ' . max(60, $olderThanSeconds) . ' SECOND)',
            [$open->getId(), $processing->getId(), ...$queues, self::MAX_RETRIES],
        );
    }

    /** Rows of other days that stopped in "processing" are never executed again by themselves. */
    private function isWithinResumePeriod(int $integrationId): bool
    {
        // created_at is filled by the database and not mapped on the entity.
        return (bool) $this->getManager()->getConnection()->fetchOne(
            'SELECT 1 FROM integration WHERE id = :id AND created_at >= DATE_SUB(NOW(), INTERVAL 3 HOUR)',
            ['id' => $integrationId],
        );
    }

    public function executeIntegration(Integration $integration, bool $lastResume = false)
    {
        $integrationId = (int) $integration->getId();
        if (!$this->acquireIntegrationExecutionLock($integrationId)) {
            return;
        }

        try {
            $integration = $this->claimIntegrationForProcessing($integrationId, $lastResume);
            if (!$integration instanceof Integration) {
                return;
            }

            $this->logSupport->logIntegrationProcessingStart($integration);

            $method = 'integrate';
            $handled = false;
            $result = null;
            $service = null;
            if ($this->marketplaceProviderRegistry instanceof MarketplaceProviderRegistry) {
                $service = $this->marketplaceProviderRegistry->resolveIntegrationHandler((string) $integration->getQueueName());
            }
            if ($service instanceof MarketplaceIntegrationHandlerInterface) {
                $handled = true;
                $result = $service->$method($integration);
            }

            if (!$handled) {
                $serviceName = 'ControleOnline\\Service\\' . $integration->getQueueName() . 'Service';
                if ($this->container->has($serviceName)) {
                    $service = $this->container->get($serviceName);
                    if (method_exists($service, $method)) {
                        $handled = true;
                        $result = $service->$method($integration);
                    }
                }
            }

            if ($handled && $this->marketplaceFinancialGuard->shouldGenerateMarketplaceFinancial($integration, $result)) {
                try {
                    $this->container
                        ->get(MarketplaceOrderFinancialGenerationService::class)
                        ->generate($result);
                } catch (Throwable $exception) {
                    if (!str_contains($exception->getMessage(), 'Resumo financeiro da integracao indisponivel')) {
                        throw $exception;
                    }

                    if ($this->loggerService instanceof LoggerService) {
                        $this->loggerService
                            ->getLogger('integration')
                            ->warning('Marketplace financial generation skipped', [
                                'integrationId' => $integration->getId(),
                                'queueName' => $integration->getQueueName(),
                                'class' => $exception::class,
                                'message' => $exception->getMessage(),
                            ]);
                    }
                }
            }

            $managedIntegration = $this->reloadIntegration((int) $integration->getId());
            if (!$managedIntegration) {
                return;
            }

            if ($handled && IntegrationPureHelpers::isEphemeralQueue($managedIntegration)) {
                $manager = $this->getManager();
                $manager->remove($managedIntegration);
                $manager->flush();

                return;
            }

            if (!$handled) {
                $managedIntegration->setStatus($this->statusService->discoveryStatus('closed', 'not implemented', 'integration'));
            } else {
                $managedIntegration->setStatus($this->statusService->discoveryStatus('closed', 'closed', 'integration'));
            }

            $manager = $this->getManager();
            $manager->persist($managedIntegration);
            $manager->flush();
        } catch (Throwable $exception) {
            try {
                $this->handleRetryableFailure($integrationId, $exception);
            } catch (Throwable $recording) {
                // Running it again would repeat half of the work: it ends here, visible. A deploy is not a failure.
                IntegrationPureHelpers::isDeployInProgress($exception) || IntegrationPureHelpers::isDeployInProgress($recording)
                    ? $this->forceStatus($integrationId, 'open', 'open', $exception)
                    : $this->forceStatus($integrationId, 'pending', 'error', $exception);
            }
        } finally {
            $this->releaseIntegrationExecutionLock($integrationId);
        }
    }

    /**
     * How a stored webhook row is now, fresh from the database. It is executed by Messenger only, in the command
     * line: some services behave differently when there is an HTTP request (OrderProductService recalculates the
     * order), so the endpoint of the worker waits here and never executes.
     */
    public function webhookRowState(int $integrationId): string
    {
        $this->getManager()->clear();
        $integration = $this->reloadIntegration($integrationId);
        $status = $integration?->getStatus();
        $names = array_map(static fn (?string $name): string => strtolower(trim((string) $name)), [$status?->getStatus(), $status?->getRealStatus()]);

        return match (true) {
            in_array('error', $names, true) => self::EXECUTION_FAILED,
            in_array('processing', $names, true) => self::EXECUTION_BUSY,
            // Failed at least once: Messenger already has the message that tries again later.
            in_array('open', $names, true) => $integration->getRetry() > 0 ? self::EXECUTION_RETRY : self::EXECUTION_BUSY,
            default => self::EXECUTION_DONE,
        };
    }

    /**
     * Webhook rows of the current tenant stopped for more than $minutes, so that a long outage never stays silent.
     * It only counts: old rows are not executed by themselves.
     *
     * @param list<array{0: int, 1: int}> $ignore ranges of ids already known
     */
    public function countStoppedWebhookRows(int $minutes, array $ignore = []): int
    {
        $parameters = [
            $this->statusService->discoveryStatus('open', 'open', 'integration')->getId(),
            $this->statusService->discoveryStatus('pending', 'processing', 'integration')->getId(),
            ...self::WEBHOOK_QUEUES,
        ];
        $sql = 'SELECT COUNT(*) FROM integration WHERE queue_status_id IN (?, ?)
            AND queue_name IN (' . implode(',', array_fill(0, count(self::WEBHOOK_QUEUES), '?')) . ')
            AND created_at BETWEEN DATE_SUB(NOW(), INTERVAL 30 DAY) AND DATE_SUB(NOW(), INTERVAL ' . max(1, $minutes) . ' MINUTE)';
        foreach ($ignore as [$from, $to]) {
            $sql .= ' AND id NOT BETWEEN ? AND ?';
            array_push($parameters, (int) $from, (int) $to);
        }

        return (int) $this->getManager()->getConnection()->fetchOne($sql, $parameters);
    }

    /**
     * Last resort when a failure cannot be recorded through the entity manager (it refuses every flush after some
     * errors): plain SQL, so the row never stays in "processing". The body stays in the row.
     */
    private function forceStatus(int $integrationId, string $realStatus, string $status, Throwable $exception): void
    {
        $manager = $this->getManager();
        $manager->clear();
        $connection = $manager->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $connection->executeStatement(
            "UPDATE integration SET queue_status_id = (SELECT id FROM status
               WHERE context = 'integration' AND real_status = ? AND status = ? LIMIT 1)
             WHERE id = ?",
            [$realStatus, $status, $integrationId],
        );
        if ($status === 'open') {
            $this->bus->dispatch(new SendIntegrationMessage($integrationId), [new DelayStamp(self::RETRY_DELAY_MS)]);
        }
        $this->loggerService?->getLogger('integration')->error('Integration failure could not be recorded, status set directly', [
            'integrationId' => $integrationId,
            'status' => $status,
            'class' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }

    private function handleRetryableFailure(int $integrationId, Throwable $exception): void
    {
        if ($integrationId <= 0) {
            return;
        }

        $managedIntegration = $this->reloadIntegration($integrationId);
        if (!$managedIntegration) {
            return;
        }

        // The API being replaced by a deploy is not a failure of the row: no retry is used.
        if (!IntegrationPureHelpers::isDeployInProgress($exception)) {
            $managedIntegration->incrementRetry();
        }
        $this->logSupport->logIntegrationFailure($managedIntegration, $exception);

        if ($managedIntegration->getRetry() <= self::MAX_RETRIES) {
            $managedIntegration->setStatus($this->statusService->discoveryStatus('open', 'open', 'integration'));
            $manager = $this->getManager();
            $connection = $manager->getConnection();
            $connection->beginTransaction();
            try {
                $manager->persist($managedIntegration);
                $manager->flush();
                // Together: an open row always has the message that runs it again.
                $this->bus->dispatch(
                    new SendIntegrationMessage($managedIntegration->getId()),
                    [new DelayStamp(self::RETRY_DELAY_MS * max(1, $managedIntegration->getRetry()))]
                );
                $connection->commit();
            } catch (Throwable $recording) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $recording;
            }

            return;
        }

        $managedIntegration->setStatus($this->statusService->discoveryStatus('pending', 'error', 'integration'));
        $manager = $this->getManager();
        $manager->persist($managedIntegration);
        $manager->flush();
    }

    public function getWebsocketOpen(array $devices = [], $limit = 100): array
    {
        $manager = $this->getManager();
        $search = [
            'queueName' => ['Websocket'],
            'status' => $this->statusService->discoveryStatus('open', 'open', 'integration')
        ];

        if (!empty($devices))
            $search['device'] = $manager->getRepository(Device::class)->findBy(['device' => $devices], null, $limit);

        return $manager->getRepository(Integration::class)->findBy($search);
    }

    public function setDelivered(Integration $integration)
    {
        $manager = $this->getManager();
        if (IntegrationPureHelpers::isEphemeralQueue($integration)) {
            $manager->remove($integration);
            $manager->flush();

            return $integration;
        }

        $status = $this->statusService->discoveryStatus('closed', 'closed', 'integration');

        $integration->setStatus($status);
        $manager->persist($integration);
        $manager->flush();

        return $integration;
    }

    public function cleanupExpiredEphemeralIntegrations(?\DateTimeInterface $cutoff = null): array
    {
        $cutoff ??= new \DateTimeImmutable('-24 hours');
        $manager = $this->getManager();
        $connection = $manager->getConnection();

        $deleted = (int) $connection->executeStatement(
            'DELETE FROM integration WHERE ' . IntegrationPureHelpers::EXPIRED_ROWS_SQL,
            [
                'queueNames' => IntegrationPureHelpers::EPHEMERAL_QUEUE_NAMES,
                'processedQueueNames' => IntegrationPureHelpers::PROCESSED_QUEUE_NAMES,
                'cutoff' => $cutoff->format('Y-m-d H:i:s'),
            ],
            [
                'queueNames' => \Doctrine\DBAL\ArrayParameterType::STRING,
                'processedQueueNames' => \Doctrine\DBAL\ArrayParameterType::STRING,
            ]
        );

        return [
            'deletedTotal' => $deleted,
            'queueNames' => IntegrationPureHelpers::EPHEMERAL_QUEUE_NAMES,
            'cutoff' => $cutoff->format(\DateTimeInterface::ATOM),
        ];
    }

    public function setError(Integration $integration)
    {
        $manager = $this->getManager();
        $status = $this->statusService->discoveryStatus('pending', 'error', 'integration');

        $integration->setStatus($status);
        $manager->persist($integration);
        $manager->flush();

        return $integration;
    }

    public function addIntegration(string $message, string $queueNane, ?Device $device = null, ?User $user = null, ?People $people = null): Integration
    {
        $status = $this->statusService->discoveryStatus('open', 'open', 'integration');
        if (is_array($message) && isset($message['destination']))
            unset($message['destination']);
        $integration = new Integration();
        $integration->setDevice($device);
        $integration->setStatus($status);
        $integration->setQueueName($queueNane);
        $integration->setBody($message);
        $integration->setUser($user);
        $integration->setPeople($people);

        if ($device instanceof Device && $this->deferRealtime($message, $queueNane, $device)) {
            // Kept by the batch scope: sent grouped when the job ends (not persisted here).
            return $integration;
        }

        if (RealtimeChannel::firebaseOnly($queueNane)) {
            // No WebSocket server reads the queue any more: the event goes only to Firebase (not persisted).
            $this->realtimeFirebase?->publish($message, $queueNane, [$device]);

            return $integration;
        }

        $existing = $this->alreadyQueuedByThisWebhook($integration);
        if ($existing instanceof Integration) {
            return $existing;
        }
        $this->persistAndDispatch($integration);
        $this->realtimeFirebase?->publish($message, $queueNane, [$device]);

        return $integration;
    }

    public function addDeviceIntegrations(string $message, string $queueName, array $devices): array
    {
        $devices = array_values(array_filter(
            $devices,
            fn (mixed $device): bool => !($device instanceof Device && $this->deferRealtime($message, $queueName, $device))
        ));

        if (RealtimeChannel::firebaseOnly($queueName)) {
            $this->realtimeFirebase?->publish($message, $queueName, $devices);

            return array_map(fn (mixed $device): Integration => $this->transientIntegration($message, $queueName, $device), $devices);
        }

        $integrations = (new IntegrationBatchDispatcher($this->getManager(), $this->bus))->queueDevices($message, $queueName, $devices, $this->statusService);
        $this->realtimeFirebase?->publish($message, $queueName, $devices);

        return $integrations;
    }

    /** Firebase-only realtime event: same shape callers got before, never persisted. */
    private function transientIntegration(string $message, string $queueName, mixed $device): Integration
    {
        $integration = new Integration();
        $integration->setDevice($device instanceof Device ? $device : null);
        $integration->setStatus($this->statusService->discoveryStatus('open', 'open', 'integration'));
        $integration->setQueueName($queueName);
        $integration->setBody($message);

        return $integration;
    }

    /**
     * Inside a worker job or maintenance routine (RealtimeBatch, api-platform-common#135) the order refresh events
     * of the Websocket queue are kept per device and queued once, grouped, at the end of the batch.
     */
    private function deferRealtime(string $message, string $queueName, Device $device): bool
    {
        if (strcasecmp($queueName, 'Websocket') !== 0 || !class_exists(RealtimeBatch::class) || !RealtimeBatch::isActive()) {
            return false;
        }

        $key = (string) ($device->getId() ?: 'obj' . spl_object_id($device));

        return RealtimeBatch::defer($key, $device, $message, function (mixed $device, string $message): void {
            $this->queueGroupedRealtime($device, $message);
        });
    }

    private function queueGroupedRealtime(Device $device, string $message): void
    {
        try {
            $id = $device->getId();
            // The job may have cleared the entity manager: queue against a managed device.
            $managed = $id ? $this->getManager()->find(Device::class, $id) : null;
            $this->addIntegration($message, 'Websocket', $managed instanceof Device ? $managed : $device);
        } catch (Throwable $exception) {
            if ($this->loggerService instanceof LoggerService) {
                $this->loggerService
                    ->getLogger('integration')
                    ->warning('Grouped websocket event not queued', [
                        'deviceId' => $device->getId(),
                        'class' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
            }
        }
    }
    public function addManagerPushIntegrations(string $message, People $people, ?User $user = null): int
    {
        if ($this->isOrderCreatedPush($message) && !$this->isNewOrderPushEnabled($people)) {
            return 0;
        }

        if ($this->deferManagerPush($message, $people, $user)) {
            return 0;
        }

        return $this->queueManagerPush($message, $people, $user);
    }

    /**
     * Inside a worker batch (RealtimeBatch, api-platform-common#139) the order.created pushes of a company are kept
     * and sent once when the batch ends; a historical batch (backfill) sends none. Webhooks and screens are not in a
     * batch and push at once.
     */
    private function deferManagerPush(string $message, People $people, ?User $user): bool
    {
        if (!class_exists(RealtimeBatch::class) || !method_exists(RealtimeBatch::class, 'deferPush') || !RealtimeBatch::isActive()) {
            return false;
        }
        $payload = json_decode($message, true);
        if (!is_array($payload) || ($payload['event'] ?? null) !== 'order.created') {
            return false;
        }

        $key = (string) ($people->getId() ?: 'obj' . spl_object_id($people));

        return RealtimeBatch::deferPush($key, [$people, $user], $message, function (mixed $target, array $messages): void {
            [$people, $user] = $target;
            $this->queueBatchedManagerPush($people, $user, $messages);
        });
    }

    /** One push for the orders created in a batch: the order itself when there is one, a summary otherwise. */
    private function queueBatchedManagerPush(People $people, ?User $user, array $messages): void
    {
        try {
            $id = $people->getId();
            $managed = $id ? $this->getManager()->find(People::class, $id) : null;
            $people = $managed instanceof People ? $managed : $people;
            $this->queueManagerPush(IntegrationPureHelpers::batchedOrderCreatedPush($messages), $people, $user);
        } catch (Throwable $exception) {
            if ($this->loggerService instanceof LoggerService) {
                $this->loggerService
                    ->getLogger('integration')
                    ->warning('Batched manager push not queued', [
                        'peopleId' => $people->getId(),
                        'class' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
            }
        }
    }

    private function queueManagerPush(string $message, People $people, ?User $user = null): int
    {
        $devices = $this->resolveManagerPushTargetDevices($people);
        // One push per order and device: a second dispatch of the same order is ignored.
        $alreadyQueued = $devices !== [] ? $this->devicesAlreadyPushed($message, $people) : [];

        $count = 0;
        foreach ($devices as $device) {
            if (isset($alreadyQueued[(int) $device->getId()])) {
                continue;
            }
            $this->addIntegration($message, 'PushNotification', $device, $user, $people);
            $count++;
        }

        return $count;
    }

    private function resolveManagerPushTargetDevices(People $people): array
    {
        $deviceConfigs = $this->getManager()->getRepository(DeviceConfig::class)->findBy([
            'people' => $people,
        ]);

        $devices = [];
        $seenTokens = [];
        foreach ($deviceConfigs as $deviceConfig) {
            if (
                !$deviceConfig instanceof DeviceConfig
                || strtoupper(trim((string) $deviceConfig->getType())) !== 'MANAGER'
            ) {
                continue;
            }

            $device = $deviceConfig->getDevice();
            $tokens = array_column(IntegrationPureHelpers::managerPushEntries($device?->getMetadata()), 'token');
            if (array_diff($tokens, $seenTokens) === []) {
                continue;
            }

            array_push($seenTokens, ...$tokens);
            $devices[] = $device;
        }

        return $devices;
    }

    private function isOrderCreatedPush(string $message): bool
    {
        $payload = json_decode($message, true);

        return is_array($payload) && ($payload['event'] ?? null) === 'order.created';
    }

    private function isNewOrderPushEnabled(People $people): bool
    {
        try {
            $value = $this->getManager()->getConnection()->fetchOne(
                'SELECT config_value FROM config WHERE people_id = :people AND config_key = :configKey ORDER BY id DESC LIMIT 1',
                ['people' => (int) $people->getId(), 'configKey' => IntegrationPureHelpers::NEW_ORDER_PUSH_CONFIG_KEY],
            );
        } catch (Throwable) {
            // A broken read must never silence sales.
            return true;
        }

        return IntegrationPureHelpers::isNewOrderPushEnabled($value === false ? null : $value);
    }

    /** @return array<int, true> ids of the devices that already have the new order push of this message */
    private function devicesAlreadyPushed(string $message, People $people): array
    {
        $payload = json_decode($message, true);
        $orderId = (string) ($payload['orderId'] ?? $payload['order'] ?? '');
        if (($payload['event'] ?? null) !== 'order.created' || $orderId === '') {
            return [];
        }

        try {
            $ids = $this->getManager()->getConnection()->fetchFirstColumn(
                "SELECT device_id FROM integration
                  WHERE queue_name = 'PushNotification' AND people_id = :people
                    AND body LIKE :event AND body LIKE :orderId",
                [
                    'people' => (int) $people->getId(),
                    'event' => '%"event":"order.created"%',
                    'orderId' => '%"orderId":"' . (int) $orderId . '"%',
                ],
            );
        } catch (Throwable) {
            return [];
        }

        return array_fill_keys(array_map('intval', $ids), true);
    }

    public function addIntegrationWithHeaders(
        string $message,
        string $queueNane,
        ?array $headers = null,
        ?Device $device = null,
        ?User $user = null,
        ?People $people = null
    ): Integration {
        $status = $this->statusService->discoveryStatus('open', 'open', 'integration');
        if (is_array($message) && isset($message['destination'])) {
            unset($message['destination']);
        }

        $integration = new Integration();
        $integration->setDevice($device);
        $integration->setStatus($status);
        $integration->setQueueName($queueNane);
        $integration->setBody($message);
        $integration->setHeaders($headers ? json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
        $integration->setUser($user);
        $integration->setPeople($people);

        $existing = $this->alreadyQueuedByThisWebhook($integration);
        if ($existing instanceof Integration) {
            return $existing;
        }
        $this->persistAndDispatch($integration);

        return $integration;
    }

    /**
     * A webhook event tried again must find the row of its first try. Handlers with a provider event id look
     * for it themselves; the others (Asaas, ClickSign, WhatsApp) get a key made of the event and the position.
     */
    private function alreadyQueuedByThisWebhook(Integration $integration): ?Integration
    {
        if (!WebhookIntegrationScope::isActive() || IntegrationPureHelpers::isEphemeralQueue($integration)) {
            return null;
        }
        $headers = json_decode((string) $integration->getHeaders(), true);
        $headers = is_array($headers) ? $headers : [];
        if (trim((string) ($headers['webhook']['event_id'] ?? '')) !== '') {
            return null;
        }
        $key = (string) WebhookIntegrationScope::nextRowKey();
        $headers['webhook'] = ['event_id' => $key] + (array) ($headers['webhook'] ?? []);
        $integration->setHeaders((string) json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $existing = $this->findRecentIntegrationIdByWebhookEvent((string) $integration->getQueueName(), $key);

        return $existing === null ? null : $this->reloadIntegration($existing);
    }

    /** Puts a failed integration (status error) back in the queue and dispatches it (api-platform-integration#436). */
    public function reopen(int $integrationId): bool
    {
        $integration = $this->reloadIntegration($integrationId);
        if (!$integration instanceof Integration) {
            return false;
        }
        $status = $integration->getStatus();
        if (strtolower(trim((string) $status?->getStatus())) !== 'error') {
            return false;
        }
        $integration->setRetry(0);
        $integration->setStatus($this->statusService->discoveryStatus('open', 'open', 'integration'));
        $manager = $this->getManager();
        $manager->persist($integration);
        $manager->flush();
        $this->bus->dispatch(new SendIntegrationMessage($integrationId));

        return true;
    }

    public function findRecentIntegrationIdByWebhookEvent(
        string $queueName,
        string $eventId,
        int $lookbackHours = 72
    ): ?int {
        $normalizedEventId = trim((string) $eventId);
        if ($normalizedEventId === '') {
            return null;
        }

        $hours = max(1, min($lookbackHours, 24 * 30));
        $manager = $this->getManager();
        $sql = <<<SQL
            SELECT id
            FROM integration
            WHERE queue_name = :queueName
              AND created_at >= DATE_SUB(NOW(), INTERVAL {$hours} HOUR)
              AND (
                    JSON_UNQUOTE(JSON_EXTRACT(headers, '$.webhook.event_id')) = :eventId
                    OR JSON_UNQUOTE(JSON_EXTRACT(body, '$.__webhook.event_id')) = :eventId
              )
            ORDER BY id DESC
            LIMIT 1
        SQL;

        try {
            $existingId = $manager->getConnection()->fetchOne($sql, [
                'queueName' => $queueName,
                'eventId' => $normalizedEventId,
            ]);
        } catch (\Throwable $e) {
            // Fallback for environments without JSON path support.
            $fallbackSql = <<<SQL
                SELECT id
                FROM integration
                WHERE queue_name = :queueName
                  AND created_at >= DATE_SUB(NOW(), INTERVAL {$hours} HOUR)
                  AND (
                        headers LIKE :needle
                        OR body LIKE :bodyNeedle
                  )
                ORDER BY id DESC
                LIMIT 1
            SQL;

            $existingId = $manager->getConnection()->fetchOne($fallbackSql, [
                'queueName' => $queueName,
                'needle' => '%"event_id":"' . str_replace('"', '\"', $normalizedEventId) . '"%',
                'bodyNeedle' => '%"__webhook":{"event_id":"' . str_replace('"', '\"', $normalizedEventId) . '"%',
            ]);
        }

        if (!is_numeric($existingId)) {
            return null;
        }
        WebhookIntegrationScope::record((int) $existingId);

        return (int) $existingId;
    }
}
