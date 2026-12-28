<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\Marketplace\MarketplaceStockBroadcaster;
use ControleOnline\Service\ShopeeService;

/**
 * Shop orders and their logistics data. Buyer PII (recipient address, CPF,
 * username) is never requested from Shopee.
 *
 * @see https://open.shopee.com/documents/v2/v2.order.get_order_list
 */
class ShopeeOrderOperations
{
    public const ORDER_STATUSES = [
        'UNPAID', 'READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'COMPLETED', 'IN_CANCEL', 'CANCELLED', 'INVOICE_PENDING',
        'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'RETRY_SHIP',
    ];
    /** get_order_list accepts at most 15 days between time_from and time_to. */
    private const MAX_RANGE_SECONDS = 15 * 86400;
    private const DEFAULT_LOOKBACK_SECONDS = 7 * 86400;
    private const DETAIL_BATCH = 50;
    private const DETAIL_FIELDS = 'item_list,total_amount,pay_time,package_list,shipping_carrier,payment_method,cancel_by,cancel_reason';

    public function __construct(
        private readonly ShopeeService $shopeeService,
        private readonly ShopeeOrderImporter $importer,
        private readonly ?MarketplaceStockBroadcaster $stockBroadcaster = null,
    ) {
    }

    public function listOrders(People $company, ?string $createdFrom = null, ?string $createdTo = null, ?string $cursor = null, int $pageSize = 50, ?string $status = null): array
    {
        [$from, $to] = $this->range($createdFrom, $createdTo);
        $status = strtoupper(trim((string) $status));
        $result = $this->shopeeService->call($company, 'GET', '/api/v2/order/get_order_list', ['query' => [
            'time_range_field' => 'create_time',
            'time_from' => $from,
            'time_to' => $to,
            'page_size' => max(1, min(100, $pageSize)),
            'cursor' => $cursor !== null ? trim($cursor) : null,
            'order_status' => in_array($status, self::ORDER_STATUSES, true) ? $status : null,
            'response_optional_fields' => 'order_status',
        ]]);
        if (empty($result['success'])) {
            return $this->failure($result);
        }
        $response = $this->responseOf($result);

        return [
            'success' => true,
            'orders' => array_map(static fn (array $row): array => [
                'order_sn' => $row['order_sn'] ?? null,
                'status' => $row['order_status'] ?? null,
            ], $this->rows($response, 'order_list')),
            'more' => (bool) ($response['more'] ?? false),
            'next_cursor' => ($response['next_cursor'] ?? '') !== '' ? $response['next_cursor'] : null,
            'time_from' => date(DATE_ATOM, $from),
            'time_to' => date(DATE_ATOM, $to),
        ];
    }

    public function getOrder(People $company, string $orderSn): array
    {
        $details = $this->details($company, [trim($orderSn)]);
        if ($details === null) {
            return ['success' => false, 'error' => 'order_detail_failed'];
        }
        if ($details === []) {
            return ['success' => false, 'error' => 'order_not_found'];
        }

        return ['success' => true, 'order' => $details[0]];
    }

    public function getTrackingNumber(People $company, string $orderSn, ?string $packageNumber = null): array
    {
        $result = $this->shopeeService->call($company, 'GET', '/api/v2/logistics/get_tracking_number', ['query' => [
            'order_sn' => trim($orderSn),
            'package_number' => $packageNumber !== null ? trim($packageNumber) : null,
        ]]);
        if (empty($result['success'])) {
            return $this->failure($result);
        }
        $response = $this->responseOf($result);

        return [
            'success' => true,
            'order_sn' => trim($orderSn),
            'tracking_number' => ($response['tracking_number'] ?? '') !== '' ? $response['tracking_number'] : null,
        ];
    }

    /**
     * Imports the orders created in the window as local sale orders and refreshes the ones already imported (status,
     * cancellation). Idempotent by order_sn. Each order moves the ERP stock once; the products whose stock moved are
     * pushed to the other channels (Mercado Livre, Amazon...) right away.
     */
    public function importOrders(People $company, ?string $createdFrom = null, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $list = $this->listOrders($company, $createdFrom, null, null, $limit);
        if (empty($list['success'])) {
            return ['success' => false, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'orders' => [], 'error' => $list['error']];
        }
        // Follow the cursor (at most 5 pages) so a busy day is not cut after the first page.
        for ($page = 1; $page < 5 && $list['more'] && $list['next_cursor'] !== null; $page++) {
            $next = $this->listOrders($company, $createdFrom, null, $list['next_cursor'], $limit);
            if (empty($next['success'])) {
                break;
            }
            $list['orders'] = array_merge($list['orders'], $next['orders']);
            $list['more'] = $next['more'];
            $list['next_cursor'] = $next['next_cursor'];
        }
        $counts = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $rows = [];
        $orderSns = array_values(array_filter(array_map(static fn (array $order): string => (string) ($order['order_sn'] ?? ''), $list['orders'])));
        $details = $orderSns === [] ? [] : $this->details($company, $orderSns);
        if ($details === null) {
            return ['success' => false, 'error' => 'order_detail_failed'] + $counts + ['orders' => $rows];
        }
        $movedProducts = [];
        foreach ($details as $detail) {
            try {
                $result = $this->importer->sync($company, $detail);
            } catch (\Throwable) {
                $counts['failed']++;
                $rows[] = ['order_sn' => $detail['order_sn'], 'local_id' => null, 'status' => 'import_failed'];
                continue;
            }
            $counts[$result['created'] ? 'imported' : 'updated']++;
            array_push($movedProducts, ...$result['products']);
            $rows[] = ['order_sn' => $detail['order_sn'], 'local_id' => $result['order']->getId(), 'status' => $result['created'] ? 'imported' : 'synced', 'stock_moved' => count($result['products'])];
        }
        $this->shopeeService->store()->storeState($company, [
            'last_orders_import_at' => date('Y-m-d H:i:s'),
            'last_orders_import_count' => $counts['imported'],
        ]);
        $propagated = $movedProducts !== [] && $this->stockBroadcaster !== null
            ? $this->stockBroadcaster->broadcast($company, $movedProducts, ['shopee'])
            : [];

        return ['success' => $counts['failed'] === 0] + $counts + ['orders' => $rows, 'more' => $list['more'], 'stock_propagated' => $propagated];
    }

    /** @return list<array<string, mixed>>|null */
    private function details(People $company, array $orderSns): ?array
    {
        $orders = [];
        foreach (array_chunk(array_values(array_filter($orderSns)), self::DETAIL_BATCH) as $chunk) {
            $result = $this->shopeeService->call($company, 'GET', '/api/v2/order/get_order_detail', ['query' => [
                'order_sn_list' => implode(',', $chunk),
                'response_optional_fields' => self::DETAIL_FIELDS,
            ]]);
            if (empty($result['success'])) {
                return null;
            }
            foreach ($this->rows($this->responseOf($result), 'order_list') as $order) {
                $orders[] = $this->summarizeOrder($order);
            }
        }

        return $orders;
    }

    private function summarizeOrder(array $order): array
    {
        return [
            'order_sn' => (string) ($order['order_sn'] ?? ''),
            'status' => $order['order_status'] ?? null,
            'create_time' => $this->isoTime($order['create_time'] ?? null),
            'update_time' => $this->isoTime($order['update_time'] ?? null),
            'pay_time' => $this->isoTime($order['pay_time'] ?? null),
            'currency' => $order['currency'] ?? null,
            'total_amount' => $order['total_amount'] ?? null,
            'payment_method' => $order['payment_method'] ?? null,
            'shipping_carrier' => $order['shipping_carrier'] ?? null,
            'cancel_by' => $order['cancel_by'] ?? null,
            'cancel_reason' => $order['cancel_reason'] ?? null,
            'packages' => array_map(static fn (array $package): array => [
                'package_number' => $package['package_number'] ?? null,
                'logistics_status' => $package['logistics_status'] ?? null,
                'shipping_carrier' => $package['shipping_carrier'] ?? null,
            ], $this->rows($order, 'package_list')),
            'items' => array_map(static fn (array $item): array => [
                'item_id' => $item['item_id'] ?? null,
                'item_name' => $item['item_name'] ?? null,
                'item_sku' => $item['item_sku'] ?? null,
                'model_id' => $item['model_id'] ?? null,
                'model_name' => $item['model_name'] ?? null,
                'model_sku' => $item['model_sku'] ?? null,
                'quantity' => (int) ($item['model_quantity_purchased'] ?? 0),
                'unit_price' => $item['model_discounted_price'] ?? $item['model_original_price'] ?? null,
            ], $this->rows($order, 'item_list')),
        ];
    }

    /** @return array{0:int, 1:int} unix time_from/time_to clamped to Shopee's 15-day window */
    private function range(?string $from, ?string $to): array
    {
        $end = $this->parseTime($to) ?? time();
        $start = $this->parseTime($from) ?? $end - self::DEFAULT_LOOKBACK_SECONDS;
        if ($start >= $end) {
            $start = $end - self::DEFAULT_LOOKBACK_SECONDS;
        }

        return [max($start, $end - self::MAX_RANGE_SECONDS), $end];
    }

    private function parseTime(?string $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    private function isoTime(mixed $value): ?string
    {
        return is_numeric($value) && (int) $value > 0 ? date(DATE_ATOM, (int) $value) : null;
    }

    private function responseOf(array $result): array
    {
        return is_array($result['data']['response'] ?? null) ? $result['data']['response'] : [];
    }

    private function rows(array $data, string $key): array
    {
        return array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], 'is_array'));
    }

    private function failure(array $result): array
    {
        return ['success' => false, 'error' => $result['error'] ?? 'request_failed', 'message' => $result['message'] ?? null];
    }
}
