<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class PushNotificationService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private ManagerOrderPushService $managerOrderPushService,
        private LoggerInterface $logger,
        private ?FirebaseCloudMessagingService $firebaseCloudMessagingService = null
    ) {}

    public function integrate(Integration $integration): void
    {
        $payload = json_decode((string) $integration->getBody(), true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid PushNotification payload.');
        }

        $eventName = trim((string) ($payload['event'] ?? ''));
        if (in_array($eventName, [IntegrationPureHelpers::PRINT_SPOOL_EVENT, IntegrationPureHelpers::PRINT_REQUEST_EVENT], true)) {
            $this->sendPrintSpool($payload, $integration);

            return;
        }

        if ($eventName === 'order.created') {
            $this->sendOrderCreated($payload, $integration);

            return;
        }

        $company = $this->resolveCompany($payload, $integration);
        if (!$company instanceof People) {
            $this->logger->warning('Manager push notification skipped because company was not found.', [
                'integrationId' => $integration->getId(),
                'event' => $eventName,
            ]);

            throw new \RuntimeException('Manager push notification company was not found.');
        }

        $sentCount = $this->managerOrderPushService->sendCompanyEventNotification(
            $company,
            $payload,
            $integration->getDevice()
        );
        if ($sentCount <= 0) {
            throw new \RuntimeException('Manager push notification was not sent to any token.');
        }
    }

    /**
     * Wakes the device that prints a spool (api-platform-integration#586): a data-only FCM message, so its background
     * service fetches /spools even with the app closed. No token means the device only gets the WebSocket event,
     * which is not an error and is not retried.
     */
    private function sendPrintSpool(array $payload, Integration $integration): void
    {
        $device = $integration->getDevice();
        $tokens = $device instanceof Device ? IntegrationPureHelpers::extractPrintAndroidPushTokens($device) : [];
        if ($tokens === [] || !$this->firebaseCloudMessagingService instanceof FirebaseCloudMessagingService) {
            $this->logger->info('Print wake-up push skipped: device without Android push token.', [
                'integrationId' => $integration->getId(),
                'spoolId' => $payload['spoolId'] ?? null,
            ]);

            return;
        }

        $data = [
            'type' => 'print-spool',
            'spoolId' => (string) ($payload['spoolId'] ?? ''),
            'device' => (string) ($payload['device'] ?? ''),
            // request = label being built (device stands by); ready = spool open to print (#594).
            'stage' => ($payload['event'] ?? '') === IntegrationPureHelpers::PRINT_REQUEST_EVENT ? 'request' : 'ready',
        ];
        $sent = 0;
        foreach ($tokens as $token) {
            try {
                $this->firebaseCloudMessagingService->sendDataToToken($token, $data);
                $sent++;
            } catch (\Throwable $exception) {
                $this->logger->warning('Print wake-up push failed for one token.', [
                    'integrationId' => $integration->getId(),
                    'tokenHash' => hash('sha256', $token),
                    'class' => $exception::class,
                ]);
            }
        }

        if ($sent === 0) {
            throw new \RuntimeException('Print wake-up push was not sent to any token.');
        }
    }

    private function sendOrderCreated(array $payload, Integration $integration): void
    {
        $orderId = (int) ($payload['orderId'] ?? $payload['order'] ?? 0);
        if ($orderId <= 0) {
            throw new \InvalidArgumentException('orderId is required for order.created push notification.');
        }

        $order = $this->manager->getRepository(Order::class)->find($orderId);
        if (!$order instanceof Order) {
            $this->logger->warning('Manager order push notification skipped because order was not found.', [
                'integrationId' => $integration->getId(),
                'orderId' => $orderId,
            ]);

            throw new \RuntimeException('Manager order push notification order was not found.');
        }

        $sentCount = $this->managerOrderPushService->sendOrderCreatedNotification(
            $order,
            $integration->getDevice()
        );
        if ($sentCount <= 0) {
            throw new \RuntimeException('Manager order push notification was not sent to any token.');
        }
    }

    private function resolveCompany(array $payload, Integration $integration): ?People
    {
        $people = $integration->getPeople();
        if ($people instanceof People) {
            return $people;
        }

        $companyId = (int) (
            $payload['companyId']
            ?? $payload['company']
            ?? $payload['provider']
            ?? 0
        );

        if ($companyId <= 0) {
            return null;
        }

        $company = $this->manager->getRepository(People::class)->find($companyId);

        return $company instanceof People ? $company : null;
    }
}
