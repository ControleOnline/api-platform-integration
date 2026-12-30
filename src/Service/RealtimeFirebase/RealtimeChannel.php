<?php

namespace ControleOnline\Service\RealtimeFirebase;

/**
 * Where the "Websocket" queue goes (api-platform-integration#696). While the WebSocket server still runs, every
 * event is a queued integration row (read by websocket:start) and a Firebase inbox item. Firebase only when the
 * env REALTIME_WEBSOCKET_QUEUE is 0/false/off or the controleonline/websocket-server package is not installed:
 * no integration row is written and the per-company "realtime-firebase" opt-out no longer applies.
 */
final class RealtimeChannel
{
    public const QUEUE_NAME = 'Websocket';
    public const ENV = 'REALTIME_WEBSOCKET_QUEUE';
    public const WEBSOCKET_SERVER_CLASS = 'ControleOnline\\Service\\Server\\WebsocketServer';

    private static ?bool $override = null;

    public static function isRealtimeQueue(string $queueName): bool
    {
        return strcasecmp($queueName, self::QUEUE_NAME) === 0;
    }

    public static function websocketQueueEnabled(): bool
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $value = $_SERVER[self::ENV] ?? $_ENV[self::ENV] ?? getenv(self::ENV);
        if (is_string($value) && in_array(strtolower(trim($value)), ['0', 'false', 'off', 'no'], true)) {
            return false;
        }

        return class_exists(self::WEBSOCKET_SERVER_CLASS);
    }

    public static function firebaseOnly(string $queueName): bool
    {
        return self::isRealtimeQueue($queueName) && !self::websocketQueueEnabled();
    }

    /** Tests only. */
    public static function override(?bool $websocketQueueEnabled): void
    {
        self::$override = $websocketQueueEnabled;
    }
}
