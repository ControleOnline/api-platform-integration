<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Mercado Livre Full (Fulfillment) reading for the API and the MCP tools (api-platform-integration#431, epic #415).
 *
 * Official endpoints (developers.mercadolivre.com.br, "Envios Fulfillment" and "Planejamento de reposição para Fulfilment"):
 * - GET /inventories/{inventory_id}/stock/fulfillment[?include_attributes=conditions]      stock, available x not available (fora de venda);
 * - GET /stock/fulfillment/operations/search?seller_id&inventory_id&date_from&date_to&type&limit&scroll   stock operations;
 * - GET /stock/fulfillment/operations/{id}                                                 one operation;
 * - GET /marketplace/fbm/user-products/{id}/replenishment?country=                         replenishment of a product;
 * - GET /marketplace/fbm/sellers/{seller_id}/user-products/replenishment?country&limit&offset&shipping_urgency&product_tags.
 * There is no official endpoint for stock age, storage charges or creating inbound shipments: the age is an estimate
 * (MercadoLivreFull::estimateAge) and the cost only uses rates the caller informs. This class only reads.
 */
final class MercadoLivreFullApi
{
    private const WINDOWS = 7; // 7 x 60 days covers the 12 months the operations keep
    private const MAX_SCROLL_PAGES = 5;

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Stock of one or more inventory_ids, or of the inventory_ids of a listing (item_id; one per variation).
     *
     * @return array<string, mixed>
     */
    public function getStock(People $provider, ?string $itemId = null, mixed $inventoryIds = null, bool $conditions = true): array
    {
        $ids = [];
        if ($itemId !== null && $itemId !== '') {
            if (preg_match('/^ML[A-Z]\d{5,15}$/', $itemId) !== 1) {
                return self::invalid('invalid_item_id', 'item_id inválido.');
            }
            $item = $this->client->getItem($itemId, $provider);
            if (!is_array($item)) {
                return self::invalid('item_not_found', 'Anúncio não encontrado no Mercado Livre.');
            }
            if (is_string($item['inventory_id'] ?? null)) {
                $ids[] = $item['inventory_id'];
            }
            foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
                if (is_array($variation) && is_string($variation['inventory_id'] ?? null)) {
                    $ids[] = $variation['inventory_id'];
                }
            }
            if ($ids === []) {
                return ['success' => true, 'item_id' => $itemId, 'in_full' => false, 'stocks' => [], 'message' => 'O anúncio não tem inventory_id: não está no Full.'];
            }
        }
        foreach (is_array($inventoryIds) ? $inventoryIds : explode(',', (string) $inventoryIds) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 10) {
            return self::invalid('invalid_inventory_id', 'Informe de 1 a 10 inventory_id (ou item_id).');
        }
        foreach ($ids as $id) {
            if (!MercadoLivreFull::validInventoryId($id)) {
                return self::invalid('invalid_inventory_id', 'inventory_id inválido.');
            }
        }

        $stocks = [];
        $errors = [];
        foreach ($ids as $id) {
            $stock = $this->readStock($provider, $id, $conditions);
            if (isset($stock['error'])) {
                $errors[] = ['inventory_id' => $id] + $stock;
                continue;
            }
            $stocks[] = $stock['stock'];
        }
        if ($stocks === [] && $errors !== []) {
            return $errors[0];
        }

        return array_filter([
            'success' => true,
            'item_id' => $itemId,
            'stocks' => $stocks,
            'summary' => [
                'total' => array_sum(array_column($stocks, 'total')),
                'available' => array_sum(array_column($stocks, 'available')),
                'not_available' => array_sum(array_column($stocks, 'not_available')),
            ],
            'errors' => $errors,
        ], static fn (mixed $v): bool => $v !== null && $v !== []);
    }

    /** @return array<string, mixed> */
    public function listOperations(People $provider, string $sellerId, string $inventoryId, mixed $dateFrom = null, mixed $dateTo = null, ?string $type = null, int $limit = 100, ?string $scroll = null): array
    {
        if (!MercadoLivreFull::validSeller($sellerId)) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreFull::validInventoryId($inventoryId)) {
            return self::invalid('invalid_inventory_id', 'inventory_id inválido.');
        }
        $window = MercadoLivreFull::operationWindow($dateFrom, $dateTo, $this->now());
        if (!$window['ok']) {
            return self::invalid($window['error'], $window['message']);
        }
        $query = ['seller_id' => $sellerId, 'inventory_id' => $inventoryId, 'date_from' => $window['date_from'], 'date_to' => $window['date_to'], 'limit' => max(1, min(1000, $limit))];
        if ($type !== null && $type !== '') {
            if (preg_match('/^[A-Za-z_]{3,40}$/', $type) !== 1) {
                return self::invalid('invalid_type', 'type inválido (ex.: inbound_reception, sale_confirmation).');
            }
            $query['type'] = strtoupper($type);
        }
        if ($scroll !== null && $scroll !== '') {
            if (preg_match('/^[A-Za-z0-9+\/=:_\-]{1,600}$/', $scroll) !== 1) {
                return self::invalid('invalid_scroll', 'scroll inválido.');
            }
            $query['scroll'] = $scroll;
        }
        $result = $this->send('/stock/fulfillment/operations/search', $query, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_operations');
        }
        $operations = array_map(MercadoLivreFull::normalizeOperation(...), MercadoLivreFull::rows($result['body']));
        $paging = is_array($result['body']['paging'] ?? null) ? $result['body']['paging'] : [];

        return [
            'success' => true,
            'inventory_id' => $inventoryId,
            'period' => ['date_from' => $window['date_from'], 'date_to' => $window['date_to']],
            'operations' => $operations,
            'paging' => ['total' => $paging['total'] ?? null, 'scroll' => ($paging['scroll'] ?? '') !== '' ? $paging['scroll'] : null],
        ];
    }

    /** @return array<string, mixed> */
    public function getOperation(People $provider, string $operationId): array
    {
        if (preg_match('/^[1-9]\d{0,19}$/', $operationId) !== 1) {
            return self::invalid('invalid_operation_id', 'operation_id inválido.');
        }
        $result = $this->send('/stock/fulfillment/operations/' . $operationId, [], $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_operation');
        }

        return ['success' => true, 'operation' => MercadoLivreFull::normalizeOperation($result['body'])];
    }

    /** Replenishment planning of one User Product. @return array<string, mixed> */
    public function getReplenishment(People $provider, string $userProductId, string $country = 'BR'): array
    {
        if (!MercadoLivreFull::validUserProductId($userProductId)) {
            return self::invalid('invalid_user_product_id', 'user_product_id inválido (ex.: MLBU763575079).');
        }
        if (!MercadoLivreFull::validCountry($country)) {
            return self::invalid('invalid_country', 'country deve ter duas letras maiúsculas (ex.: BR).');
        }
        $result = $this->send('/marketplace/fbm/user-products/' . $userProductId . '/replenishment', ['country' => $country], $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_replenishment');
        }

        return ['success' => true, 'replenishment' => MercadoLivreFull::normalizeReplenishment($result['body']), 'partial' => $result['status'] === 206];
    }

    /** Replenishment planning of the seller's products (paged, by priority). @return array<string, mixed> */
    public function listReplenishment(People $provider, string $sellerId, string $country = 'BR', mixed $urgency = null, mixed $tags = null, int $limit = 20, int $offset = 0): array
    {
        $query = $this->replenishmentQuery($sellerId, $country, $urgency, $tags, $limit, $offset);
        if (isset($query['error'])) {
            return $query;
        }
        $result = $this->send('/marketplace/fbm/sellers/' . $sellerId . '/user-products/replenishment', $query, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_replenishment');
        }
        $rows = array_map(MercadoLivreFull::normalizeReplenishment(...), MercadoLivreFull::rows($result['body']));

        return [
            'success' => true,
            'products' => $rows,
            'warnings' => is_array($result['body']['warnings'] ?? null) ? $result['body']['warnings'] : [],
            'paging' => is_array($result['body']['paging'] ?? null) ? $result['body']['paging'] : null,
            'partial' => $result['status'] === 206,
        ];
    }

    /**
     * Full report of a page of products: replenishment planning + stock of each inventory_id (available, not available,
     * pending-entry estimate), with totals. At most 20 products (one stock call each).
     *
     * @return array<string, mixed>
     */
    public function report(People $provider, string $sellerId, string $country = 'BR', mixed $urgency = null, mixed $tags = null, int $limit = 20, int $offset = 0): array
    {
        $list = $this->listReplenishment($provider, $sellerId, $country, $urgency, $tags, $limit, $offset);
        if (empty($list['success'])) {
            return $list;
        }
        $rows = [];
        $summary = ['products' => 0, 'in_full' => 0, 'available' => 0, 'not_available' => 0, 'pending_inbound_estimate' => 0, 'suggested_quantity' => 0, 'urgent' => 0, 'aging_benefit_eligible' => 0, 'stock_errors' => 0];
        foreach ($list['products'] as $product) {
            $summary['products']++;
            $row = ['stock' => null, 'pending_inbound_estimate' => null] + $product;
            if ($product['inventory_id'] !== null) {
                $summary['in_full']++;
                $stock = $this->readStock($provider, $product['inventory_id'], false);
                if (isset($stock['error'])) {
                    $summary['stock_errors']++;
                    $row['stock_error'] = $stock['error'];
                } else {
                    $s = $stock['stock'];
                    $row['full_stock'] = ['total' => $s['total'], 'available' => $s['available'], 'not_available' => $s['not_available'], 'not_available_detail' => $s['not_available_detail']];
                    $row['pending_inbound_estimate'] = MercadoLivreFull::pendingInboundEstimate($product['stock']['total_stock'] ?? null, $s['total']);
                    $summary['available'] += $s['available'];
                    $summary['not_available'] += $s['not_available'];
                    $summary['pending_inbound_estimate'] += (int) $row['pending_inbound_estimate'];
                }
            }
            $summary['suggested_quantity'] += (int) ($product['recommendation']['suggested_quantity'] ?? 0);
            $summary['urgent'] += in_array($product['stock']['shipping_urgency'] ?? null, ['URGENT', 'THIS_WEEK'], true) ? 1 : 0;
            $summary['aging_benefit_eligible'] += $product['aging_benefit_eligible'] ? 1 : 0;
            unset($row['stock']);
            $row['planning_stock'] = $product['stock'];
            $rows[] = $row;
        }

        return [
            'success' => true,
            'products' => $rows,
            'summary' => $summary,
            'paging' => $list['paging'],
            'notes' => ['pending_inbound_estimate = stock.total_stock do planejamento (inclui a caminho, transferência e pendência fiscal) menos o total do estoque Full; é uma estimativa.', 'Estoque do Full não conta como estoque vendável do ERP.'],
        ];
    }

    /**
     * Estimated age of the stock of an inventory_id (FIFO over the last 12 months of operations) and, when the caller
     * informs rates per band, the storage-cost estimate.
     *
     * @return array<string, mixed>
     */
    public function stockAge(People $provider, string $sellerId, string $inventoryId, mixed $rates = null): array
    {
        if (!MercadoLivreFull::validSeller($sellerId)) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreFull::validInventoryId($inventoryId)) {
            return self::invalid('invalid_inventory_id', 'inventory_id inválido.');
        }
        $parsed = MercadoLivreFull::parseRates($rates);
        if ($parsed === null) {
            return self::invalid('invalid_rates', 'rates: faixas válidas ' . implode(', ', array_keys(MercadoLivreFull::BANDS)) . ' com valor entre 0 e ' . MercadoLivreFull::MAX_RATE . '.');
        }
        $stock = $this->readStock($provider, $inventoryId, false);
        if (isset($stock['error'])) {
            return $stock;
        }
        $now = $this->now();
        $operations = [];
        $end = $now->setTime(0, 0);
        for ($w = 0; $w < self::WINDOWS; $w++) {
            $start = $end->modify('-' . MercadoLivreFull::OPERATION_MAX_DAYS . ' days');
            $floor = $now->setTime(0, 0)->modify('-' . MercadoLivreFull::OPERATION_MAX_BACK_DAYS . ' days');
            if ($start < $floor) {
                $start = $floor;
            }
            if ($start >= $end) {
                break;
            }
            $scroll = null;
            for ($page = 0; $page < self::MAX_SCROLL_PAGES; $page++) {
                $query = ['seller_id' => $sellerId, 'inventory_id' => $inventoryId, 'date_from' => $start->format('Y-m-d'), 'date_to' => $end->format('Y-m-d'), 'limit' => 1000];
                if ($scroll !== null) {
                    $query['scroll'] = $scroll;
                }
                $result = $this->send('/stock/fulfillment/operations/search', $query, $provider);
                if (!$result['ok']) {
                    return ['inventory_id' => $inventoryId] + $this->failure($result, 'stock_age');
                }
                foreach (MercadoLivreFull::rows($result['body']) as $row) {
                    $op = MercadoLivreFull::normalizeOperation($row);
                    $operations[(string) $op['id']] = $op;
                }
                $scroll = $result['body']['paging']['scroll'] ?? null;
                if (!is_string($scroll) || $scroll === '' || MercadoLivreFull::rows($result['body']) === []) {
                    break;
                }
            }
            $end = $start;
        }
        $age = MercadoLivreFull::estimateAge(array_values($operations), $stock['stock']['available'], $now);

        return [
            'success' => true,
            'inventory_id' => $inventoryId,
            'stock' => $stock['stock'],
            'age' => $age,
            'storage_cost' => MercadoLivreFull::storageCost($age['bands'], $parsed),
            'operations_read' => count($operations),
        ];
    }

    /** @return array{stock: array<string, mixed>}|array<string, mixed> */
    private function readStock(People $provider, string $inventoryId, bool $conditions): array
    {
        $query = $conditions ? ['include_attributes' => 'conditions'] : [];
        $result = $this->send('/inventories/' . $inventoryId . '/stock/fulfillment', $query, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_stock');
        }
        $stock = MercadoLivreFull::normalizeStock($result['body']);
        $stock['inventory_id'] ??= $inventoryId;

        return ['stock' => $stock];
    }

    /** @return array<string, scalar>|array<string, mixed> */
    private function replenishmentQuery(string $sellerId, string $country, mixed $urgency, mixed $tags, int $limit, int $offset): array
    {
        if (!MercadoLivreFull::validSeller($sellerId)) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreFull::validCountry($country)) {
            return self::invalid('invalid_country', 'country deve ter duas letras maiúsculas (ex.: BR).');
        }
        $urgencies = MercadoLivreFull::enumList($urgency, MercadoLivreFull::URGENCIES);
        if ($urgencies === null) {
            return self::invalid('invalid_urgency', 'shipping_urgency: ' . implode(', ', MercadoLivreFull::URGENCIES) . '.');
        }
        $productTags = MercadoLivreFull::enumList($tags, MercadoLivreFull::PRODUCT_TAGS);
        if ($productTags === null) {
            return self::invalid('invalid_product_tags', 'product_tags: ' . implode(', ', MercadoLivreFull::PRODUCT_TAGS) . '.');
        }
        $query = ['country' => $country, 'limit' => max(1, min(20, $limit)), 'offset' => max(0, min(100000, $offset))];
        if ($urgencies !== []) {
            $query['shipping_urgency'] = implode(',', $urgencies);
        }
        if ($productTags !== []) {
            $query['product_tags'] = implode(',', $productTags);
        }

        return $query;
    }

    /**
     * @param array<string, scalar> $query
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function send(string $path, array $query, People $provider): array
    {
        $response = $this->client->sendFulfillment('GET', $path, $query, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre full failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }
}
