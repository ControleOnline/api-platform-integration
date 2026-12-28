<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\Marketplace\MarketplaceStockBroadcaster;

/**
 * Seller orders (Orders API v0). Only non-restricted fields are returned:
 * buyer name/address need a Restricted Data Token and are never fetched.
 *
 * @see https://developer-docs.amazon.com/sp-api/docs/orders-api-v0-reference
 */
class AmazonSpOrderOperations
{
    private const ORDERS = '/orders/v0/orders';
    private const DEFAULT_LOOKBACK = '-7 days';

    public function __construct(
        private readonly AmazonSpService $amazonSpService,
        private readonly AmazonSpOrderImporter $importer,
        private readonly ?AmazonSpFeedOperations $feeds = null,
        private readonly ?MarketplaceStockBroadcaster $broadcaster = null,
    ) {
    }

    public function listOrders(People $company, ?string $createdAfter = null, ?string $nextToken = null, int $limit = 50, array $statuses = []): array
    {
        $query = ['MarketplaceIds' => $this->amazonSpService->marketplaceIds($company)];
        if ($nextToken !== null && trim($nextToken) !== '') {
            $query['NextToken'] = trim($nextToken);
        } else {
            $query['CreatedAfter'] = $this->normalizeDate($createdAfter);
            $query['MaxResultsPerPage'] = max(1, min(100, $limit));
            $query['OrderStatuses'] = array_values(array_filter(array_map('trim', $statuses)));
        }
        $result = $this->amazonSpService->call($company, 'GET', self::ORDERS, ['query' => $query]);
        if (empty($result['success'])) {
            return ['success' => false, 'error' => $result['error'] ?? 'request_failed', 'message' => $result['message'] ?? null];
        }
        $payload = is_array($result['data']['payload'] ?? null) ? $result['data']['payload'] : [];

        return [
            'success' => true,
            'orders' => array_map([$this, 'summarizeOrder'], is_array($payload['Orders'] ?? null) ? $payload['Orders'] : []),
            'next_token' => $payload['NextToken'] ?? null,
        ];
    }

    public function getOrder(People $company, string $orderId): array
    {
        $orderId = trim($orderId);
        $order = $this->amazonSpService->call($company, 'GET', self::ORDERS . '/' . rawurlencode($orderId));
        if (empty($order['success'])) {
            return ['success' => false, 'error' => $order['error'] ?? 'request_failed', 'message' => $order['message'] ?? null];
        }
        $items = $this->fetchOrderItems($company, $orderId);
        if ($items === null) {
            return ['success' => false, 'error' => 'order_items_failed'];
        }

        return [
            'success' => true,
            'order' => $this->summarizeOrder(is_array($order['data']['payload'] ?? null) ? $order['data']['payload'] : []),
            'items' => $items,
        ];
    }

    /** Imports recent orders into local Order records. Idempotent by AmazonOrderId. */
    public function importOrders(People $company, ?string $createdAfter = null, int $limit = 20): array
    {
        $list = $this->listOrders($company, $createdAfter, null, max(1, min(50, $limit)));
        if (empty($list['success'])) {
            return ['success' => false, 'imported' => 0, 'skipped' => 0, 'failed' => 0, 'orders' => [], 'error' => $list['error']];
        }
        $counts = ['imported' => 0, 'skipped' => 0, 'failed' => 0];
        $rows = [];
        $moved = [];
        foreach ($list['orders'] as $order) {
            $orderId = (string) ($order['amazon_order_id'] ?? '');
            $existing = $orderId !== '' ? $this->importer->findImported($company, $orderId) : null;
            if ($orderId === '' || $existing !== null) {
                $counts['skipped']++;
                $rows[] = ['remote_id' => $orderId, 'local_id' => $existing?->getId(), 'status' => 'already_imported'];
                if ($existing !== null) {
                    // Status change on Amazon (for example a cancellation) puts the stock back, once.
                    $moved = array_merge($moved, $this->importer->refresh($company, $existing, $order));
                }
                continue;
            }
            $items = $this->fetchOrderItems($company, $orderId);
            try {
                $local = $items === null ? null : $this->importer->import($company, $order, $items);
            } catch (\Throwable) {
                $local = null;
            }
            $counts[$local !== null ? 'imported' : 'failed']++;
            if ($local !== null) {
                $moved = array_merge($moved, $this->importer->movedProducts($local));
            }
            $rows[] = ['remote_id' => $orderId, 'local_id' => $local?->getId(), 'status' => $local !== null ? 'imported' : 'import_failed'];
        }
        $this->amazonSpService->store()->storeState($company, [
            'last_orders_import_at' => date('Y-m-d H:i:s'),
            'last_orders_import_count' => $counts['imported'],
        ]);

        $moved = array_values(array_unique($moved));

        return ['success' => $counts['failed'] === 0] + $counts + ['orders' => $rows] + $this->pushStock($company, $moved);
    }

    /**
     * ERP is the single stock source: after a sale (or cancellation) the quantity of the affected products goes
     * back to Amazon and to the other channels.
     *
     * @param list<int> $productIds
     */
    private function pushStock(People $company, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $out = ['stock_moved_products' => count($productIds), 'stock_push' => []];
        if ($this->feeds !== null) {
            $out['stock_push']['amazon'] = $this->feeds->pushProducts($company, $productIds);
        }
        if ($this->broadcaster !== null) {
            $out['stock_push'] += $this->broadcaster->broadcast($company, $productIds, ['amazon']);
        }

        return $out;
    }

    /** @return list<array<string, mixed>>|null */
    private function fetchOrderItems(People $company, string $orderId): ?array
    {
        $items = [];
        $nextToken = null;
        do {
            $result = $this->amazonSpService->call($company, 'GET', self::ORDERS . '/' . rawurlencode($orderId) . '/orderItems', [
                'query' => ['NextToken' => $nextToken],
            ]);
            if (empty($result['success'])) {
                return null;
            }
            $payload = is_array($result['data']['payload'] ?? null) ? $result['data']['payload'] : [];
            foreach (is_array($payload['OrderItems'] ?? null) ? $payload['OrderItems'] : [] as $item) {
                $items[] = [
                    'order_item_id' => $item['OrderItemId'] ?? null,
                    'asin' => $item['ASIN'] ?? null,
                    'sku' => $item['SellerSKU'] ?? null,
                    'title' => $item['Title'] ?? null,
                    'quantity_ordered' => (int) ($item['QuantityOrdered'] ?? 0),
                    'quantity_shipped' => (int) ($item['QuantityShipped'] ?? 0),
                    'item_price' => $item['ItemPrice'] ?? null,
                ];
            }
            $nextToken = $payload['NextToken'] ?? null;
        } while (is_string($nextToken) && $nextToken !== '');

        return $items;
    }

    private function summarizeOrder(array $order): array
    {
        return [
            'amazon_order_id' => $order['AmazonOrderId'] ?? null,
            'purchase_date' => $order['PurchaseDate'] ?? null,
            'last_update_date' => $order['LastUpdateDate'] ?? null,
            'status' => $order['OrderStatus'] ?? null,
            'fulfillment_channel' => $order['FulfillmentChannel'] ?? null,
            'marketplace_id' => $order['MarketplaceId'] ?? null,
            'order_total' => $order['OrderTotal'] ?? null,
            'items_shipped' => $order['NumberOfItemsShipped'] ?? null,
            'items_unshipped' => $order['NumberOfItemsUnshipped'] ?? null,
        ];
    }

    private function normalizeDate(?string $value): string
    {
        try {
            $date = new \DateTimeImmutable(trim((string) $value) !== '' ? (string) $value : self::DEFAULT_LOOKBACK);
        } catch (\Exception) {
            $date = new \DateTimeImmutable(self::DEFAULT_LOOKBACK);
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
