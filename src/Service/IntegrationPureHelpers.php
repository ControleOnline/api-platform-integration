<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Integration;

/**
 * Pure helpers extracted from IntegrationService (no EM dependency).
 */
class IntegrationPureHelpers
{
    public const EPHEMERAL_QUEUE_NAMES = ['Websocket', 'PushNotification'];

    public static function isEphemeralQueue(Integration $integration): bool
    {
        foreach (self::EPHEMERAL_QUEUE_NAMES as $queueName) {
            if (strcasecmp((string) $integration->getQueueName(), $queueName) === 0) {
                return true;
            }
        }

        return false;
    }


    public static function extractManagerAndroidPushToken(Device $device): string
    {
        $metadata = $device->getMetadata();

        return trim((string) (
            $metadata['pushTokens']['manager']['android']['deviceToken'] ?? ''
        ));
    }


    public const PRINT_SPOOL_EVENT = 'print.spool';
    /** Print asked, label still being built (api-platform-integration#594): the device gets ready. */
    public const PRINT_REQUEST_EVENT = 'print.request';

    /**
     * Android push tokens of a device for print wake-ups (api-platform-integration#586): the "print" app slot
     * first, then any other app slot of the same device, without repeats.
     *
     * @return list<string>
     */
    public static function extractPrintAndroidPushTokens(Device $device): array
    {
        $slots = $device->getMetadata()['pushTokens'] ?? [];
        if (!is_array($slots)) {
            return [];
        }

        $ordered = isset($slots['print']) ? ['print' => $slots['print']] + $slots : $slots;
        $tokens = [];
        foreach ($ordered as $slot) {
            $token = is_array($slot) ? trim((string) ($slot['android']['deviceToken'] ?? '')) : '';
            if ($token !== '' && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    public const ORDERS_BATCH_CREATED_EVENT = 'orders.batch_created';

    /**
     * Manager push for the orders created inside one batch (api-platform-integration#221): the original message
     * when there is one order, otherwise a single summary ("N pedidos novos") with the order ids.
     *
     * @param list<string> $messages order.created push payloads of one company
     */
    public static function batchedOrderCreatedPush(array $messages): string
    {
        $orders = [];
        $first = null;
        foreach ($messages as $message) {
            $payload = json_decode((string) $message, true);
            if (!is_array($payload)) {
                continue;
            }
            $first ??= $payload;
            $id = (string) ($payload['orderId'] ?? $payload['order'] ?? '');
            $orders[$id !== '' ? $id : 'msg' . count($orders)] = $message;
        }

        if (count($orders) <= 1) {
            return (string) (reset($orders) ?: ($messages[0] ?? '{}'));
        }

        $count = count($orders);
        $ids = array_values(array_filter(array_keys($orders), static fn (string $id): bool => !str_starts_with($id, 'msg')));
        $summary = [
            'store' => 'orders',
            'event' => self::ORDERS_BATCH_CREATED_EVENT,
            'company' => (string) ($first['company'] ?? $first['companyId'] ?? ''),
            'companyId' => (string) ($first['companyId'] ?? $first['company'] ?? ''),
            'provider' => (string) ($first['provider'] ?? $first['companyId'] ?? ''),
            'count' => $count,
            'orders' => array_slice($ids, 0, 50),
            'notificationHeader' => sprintf('%d pedidos novos', $count),
            'notificationBody' => 'Toque para ver os pedidos.',
            'sentAt' => date(DATE_ATOM),
        ];

        return (string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
