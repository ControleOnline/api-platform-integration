<?php

namespace ControleOnline\Service\Client;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Integration;
use ControleOnline\Service\IntegrationService;

/**
 * Realtime event publisher used by orders, common, queue and integration (api-platform-integration#696).
 * Kept with this name so callers don't change; it lives here so controleonline/websocket-server can be removed.
 * Events go to the "Websocket" queue, which IntegrationService fans out to Firebase (and, while the WebSocket
 * server still runs, to the queue it reads). See RealtimeChannel.
 */
class WebsocketClient
{
    public function __construct(private IntegrationService $integrationService) {}

    /** @return list<Integration> */
    public function pushMany(array $devices, string $message): array
    {
        return $this->integrationService->addDeviceIntegrations($message, 'Websocket', $devices);
    }

    public function push(Device $device, string $message): Integration
    {
        return $this->integrationService->addIntegration($message, 'Websocket', $device);
    }
}
