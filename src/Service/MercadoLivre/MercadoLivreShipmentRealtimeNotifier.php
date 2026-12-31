<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\People;
use ControleOnline\Service\IntegrationService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sends `marketplace.shipment.updated` to the company's devices when a Mercado Livre `shipments` notification changed
 * the status of a shipment (CON-1814): the picking display updates the "Entregas de hoje" card at once. It goes
 * through IntegrationService::addDeviceIntegrations, so it reaches the WebSocket queue and Firebase alike.
 */
class MercadoLivreShipmentRealtimeNotifier
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly IntegrationService $integrationService,
    ) {
    }

    /**
     * @param list<int> $orderIds every order of the shipment
     * @return int devices notified
     */
    public function notify(People $company, array $orderIds, array $summary, bool $packed = false): int
    {
        $payload = json_encode(
            [MercadoLivreDeliveryStatus::realtimeEvent((int) $company->getId(), $orderIds, $summary, $packed)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $devices = $this->companyDevices($company);
        if ($payload === false || $devices === []) {
            return 0;
        }

        return count($this->integrationService->addDeviceIntegrations($payload, 'Websocket', $devices));
    }

    /** @return list<Device> */
    private function companyDevices(People $company): array
    {
        $devices = [];
        foreach ($this->entityManager->getRepository(DeviceConfig::class)->findBy(['people' => $company]) as $config) {
            $device = $config instanceof DeviceConfig ? $config->getDevice() : null;
            if ($device instanceof Device) {
                $devices[(string) $device->getDevice()] = $device;
            }
        }

        return array_values($devices);
    }
}
