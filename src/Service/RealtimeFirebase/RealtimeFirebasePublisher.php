<?php

namespace ControleOnline\Service\RealtimeFirebase;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Dual write of the "Websocket" queue into the Realtime Database (api-community#1023). The queue and the
 * websocket server are unchanged; this is on for every device unless a company of the device sets the config
 * "realtime-firebase" to false/0. Best effort: it never throws. In a web request the write happens after the response
 * (kernel.terminate); in workers and commands it happens at once.
 *
 * Each item is {"payload": <the exact text the websocket sends>, "createdAt": <server ms>}: the text keeps
 * lists, empty values and keys the database would reject or drop.
 */
class RealtimeFirebasePublisher implements EventSubscriberInterface
{
    public const CONFIG_KEY = 'realtime-firebase';
    private const PAUSE_AFTER_FAILURE_SECONDS = 60;
    private const MAX_PENDING = 500;

    private static bool $warnedNotConfigured = false;

    /** @var array<string, array<string, mixed>> child path => item */
    private array $pending = [];
    private int $pausedUntil = 0;
    private bool $deferred;

    public function __construct(
        private EntityManagerInterface $manager,
        private FirebaseMessagingAccount $account,
        private RealtimeDatabaseClient $database,
        private ?LoggerInterface $logger = null,
        ?bool $deferred = null,
    ) {
        $this->deferred = $deferred ?? !in_array(PHP_SAPI, ['cli', 'phpdbg'], true);
    }

    public static function getSubscribedEvents(): array
    {
        // Late, so events queued by other terminate listeners are included.
        return [KernelEvents::TERMINATE => ['flush', -100]];
    }

    /** @param iterable<object|null> $devices Device entities */
    public function publish(string $message, string $queueName, iterable $devices): void
    {
        if (!RealtimeChannel::isRealtimeQueue($queueName)) {
            return;
        }

        try {
            if (!$this->account->isConfigured()) {
                $this->warnNotConfigured();

                return;
            }

            $byId = [];
            foreach ($devices as $device) {
                if ($device !== null && $device->getId() && trim((string) $device->getDevice()) !== '') {
                    $byId[(int) $device->getId()] = (string) $device->getDevice();
                }
            }
            $enabled = $this->enabledDeviceIds(array_keys($byId));
            if ($enabled === []) {
                return;
            }

            // Resolved now: a worker may switch to another tenant database before the flush.
            $tenantKey = $this->tenantKey();
            foreach ($enabled as $id) {
                $path = RealtimeFirebaseKeys::inboxPath($tenantKey, RealtimeFirebaseKeys::encode($byId[$id]));
                $this->pending[$path . '/' . RealtimeFirebaseKeys::pushId()] = [
                    'payload' => $message,
                    'createdAt' => ['.sv' => 'timestamp'],
                ];
            }

            if (!$this->deferred || count($this->pending) >= self::MAX_PENDING) {
                $this->flush();
            }
        } catch (\Throwable $exception) {
            $this->logFailure($exception);
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        if ($pending === [] || $this->pausedUntil > time()) {
            return;
        }

        try {
            $this->database->update('', $pending);
        } catch (\Throwable $exception) {
            // An outage must not cost a timeout per event in a long-running worker.
            $this->pausedUntil = time() + self::PAUSE_AFTER_FAILURE_SECONDS;
            $this->logFailure($exception);
        }
    }

    public function tenantKey(): string
    {
        return RealtimeFirebaseKeys::encode((string) $this->manager->getConnection()->getDatabase());
    }

    /**
     * @param list<int> $deviceIds
     * @return list<int> the devices whose companies did not turn the feature off
     */
    public function enabledDeviceIds(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        if (!RealtimeChannel::websocketQueueEnabled()) {
            // Firebase is the only realtime channel now: the per-company opt-out would silence the device.
            return array_values(array_map('intval', $deviceIds));
        }

        // On for every company by default (Luiz 29/12); a company turns it off with "realtime-firebase" = false/0.
        $disabled = array_map('intval', $this->manager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT dc.device_id FROM device_configs dc
               JOIN config c ON c.people_id = dc.people_id
              WHERE dc.device_id IN (:devices) AND c.config_key = :configKey
                AND LOWER(TRIM(c.config_value)) IN (:values)',
            ['devices' => $deviceIds, 'configKey' => self::CONFIG_KEY, 'values' => ['0', 'false', '"0"', '"false"']],
            ['devices' => ArrayParameterType::INTEGER, 'values' => ArrayParameterType::STRING],
        ));
        $ids = array_values(array_diff(array_map('intval', $deviceIds), $disabled));

        return array_map('intval', $ids);
    }

    private function warnNotConfigured(): void
    {
        if (self::$warnedNotConfigured) {
            return;
        }
        self::$warnedNotConfigured = true;
        $this->logger?->warning(sprintf(
            'Realtime Firebase skipped: %s or %s is missing or invalid.',
            FirebaseMessagingAccount::ACCOUNT_ENV,
            FirebaseMessagingAccount::DATABASE_URL_ENV,
        ));
    }

    private function logFailure(\Throwable $exception): void
    {
        // Class and code only: HTTP exception messages carry URLs and response bodies.
        $this->logger?->warning('Realtime Firebase publish failed.', [
            'class' => $exception::class,
            'code' => $exception->getCode(),
        ]);
    }
}
