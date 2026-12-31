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

    /**
     * Queues whose closed rows expire with the ephemeral ones: the result already lives in its own table
     * (api-platform-accounting#66: invoice_tax keeps the XML). Open and error rows are never removed.
     */
    public const PROCESSED_QUEUE_NAMES = ['FiscalDfePurchase', 'FiscalPurchaseItems'];

    /** WHERE of the expired rows; parameters :queueNames, :processedQueueNames and :cutoff. */
    public const EXPIRED_ROWS_SQL = 'created_at < :cutoff AND (queue_name IN (:queueNames)
        OR (queue_name IN (:processedQueueNames)
            AND queue_status_id IN (SELECT id FROM status WHERE status = \'closed\' AND real_status = \'closed\')))';

    /**
     * While a deploy replaces the code and the compiled container, files and classes are missing for a minute
     * or two. That is the API being out, not a failure of the integration: it must not use its retries.
     */
    public static function isDeployInProgress(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \Error
                && preg_match('/^Failed opening required |^Class "[^"]+" not found$|^Interface "[^"]+" not found$|^Trait "[^"]+" not found$/', $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function isEphemeralQueue(Integration $integration): bool
    {
        foreach (self::EPHEMERAL_QUEUE_NAMES as $queueName) {
            if (strcasecmp((string) $integration->getQueueName(), $queueName) === 0) {
                return true;
            }
        }

        return false;
    }


    /** Company config that turns the new order push off; absent means on. */
    public const NEW_ORDER_PUSH_CONFIG_KEY = 'notify-new-order-push';

    /**
     * Manager push tokens of a device metadata: the Android app and the browser/installed web app
     * (pushTokens.manager.<android|web>), with the person signed in when each one was stored.
     *
     * @return list<array{token: string, platform: string, peopleId: int}>
     */
    public static function managerPushEntries(mixed $metadata): array
    {
        $slot = is_array($metadata) ? ($metadata['pushTokens']['manager'] ?? null) : null;
        if (!is_array($slot)) {
            return [];
        }

        $entries = [];
        foreach (['android', 'web'] as $platform) {
            $entry = $slot[$platform] ?? null;
            $token = is_array($entry) ? trim((string) ($entry['deviceToken'] ?? '')) : '';
            if ($token !== '') {
                $entries[] = ['token' => $token, 'platform' => $platform, 'peopleId' => (int) ($entry['peopleId'] ?? 0)];
            }
        }

        return $entries;
    }

    public static function isNewOrderPushEnabled(mixed $configValue): bool
    {
        if (!is_scalar($configValue)) {
            return true;
        }

        return !in_array(strtolower(trim((string) $configValue, " \t\n\r\"")), ['0', 'false', 'off', 'no'], true);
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
