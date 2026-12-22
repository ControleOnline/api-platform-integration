<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fulfillment;

/**
 * Pure rules of the fulfillment shipments screen (ui-logistic#59): which marketplaces exist, the stages of a shipment,
 * which stage is "in progress" or "processed", item validation and the grouping of the Full receipts that Mercado Livre
 * already did (history). Nothing here touches the database or a marketplace.
 *
 * A shipment is stored as an `orders` row of type `transfer` (app `Fulfillment`) whose lines (`order_product`) go from the
 * company's own warehouse (out_inventory) to the marketplace warehouse (in_inventory, type `fulfillment`). The stage and
 * the marketplace data live in `other_informations.Fulfillment`. No table was created for it.
 */
final class FulfillmentShipment
{
    public const APP = 'Fulfillment';
    public const ORDER_TYPE = 'transfer';
    public const INFO_KEY = 'Fulfillment';
    public const MAX_ITEMS = 200;
    public const MAX_QUANTITY = 1000000;

    public const BUCKET_IN_PROGRESS = 'in_progress';
    public const BUCKET_PROCESSED = 'processed';

    /** Marketplaces the screen knows. Only those with `available` have data; the rest answer "coming soon", never invented data. */
    public const MARKETPLACES = [
        'mercadolivre' => ['name' => 'Mercado Livre Full', 'available' => true, 'panel_url' => 'https://vendedores.mercadolivre.com.br/'],
        'amazon' => ['name' => 'Amazon FBA', 'available' => false, 'panel_url' => null],
        'magalu' => ['name' => 'Magalu Fulfillment', 'available' => false, 'panel_url' => null],
        'shopee' => ['name' => 'Shopee Full', 'available' => false, 'panel_url' => null],
    ];

    /** stage => [label, real_status of the order status, bucket] */
    public const STAGES = [
        'created' => ['Criado', 'open', self::BUCKET_IN_PROGRESS],
        'preparing' => ['Em preparação', 'pending', self::BUCKET_IN_PROGRESS],
        'in_transit' => ['Em trânsito', 'pending', self::BUCKET_IN_PROGRESS],
        'awaiting_receipt' => ['Aguardando recebimento', 'pending', self::BUCKET_IN_PROGRESS],
        'received' => ['Recebido', 'closed', self::BUCKET_PROCESSED],
        'received_with_divergence' => ['Recebido com divergência', 'closed', self::BUCKET_PROCESSED],
        'canceled' => ['Cancelado', 'canceled', self::BUCKET_PROCESSED],
    ];

    private const FLOW = [
        'created' => ['preparing', 'in_transit', 'awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
        'preparing' => ['in_transit', 'awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
        'in_transit' => ['awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
        'awaiting_receipt' => ['received', 'received_with_divergence', 'canceled'],
        'received' => [],
        'received_with_divergence' => [],
        'canceled' => [],
    ];

    public static function marketplace(mixed $key): ?string
    {
        $key = is_string($key) ? strtolower(trim($key)) : '';

        return isset(self::MARKETPLACES[$key]) ? $key : null;
    }

    public static function isAvailable(string $marketplace): bool
    {
        return (bool) (self::MARKETPLACES[$marketplace]['available'] ?? false);
    }

    /** @return list<array{key: string, name: string, available: bool, status: string, panel_url: ?string}> */
    public static function marketplaces(): array
    {
        $out = [];
        foreach (self::MARKETPLACES as $key => $m) {
            $out[] = ['key' => $key, 'name' => $m['name'], 'available' => $m['available'], 'status' => $m['available'] ? 'available' : 'coming_soon', 'panel_url' => $m['panel_url']];
        }

        return $out;
    }

    public static function stage(mixed $stage): ?string
    {
        return is_string($stage) && isset(self::STAGES[$stage]) ? $stage : null;
    }

    public static function bucket(string $stage): string
    {
        return self::STAGES[$stage][2] ?? self::BUCKET_IN_PROGRESS;
    }

    /** @return list<string> */
    public static function stagesOf(string $bucket): array
    {
        return array_keys(array_filter(self::STAGES, static fn (array $s): bool => $s[2] === $bucket));
    }

    public static function canMove(string $from, string $to): bool
    {
        return in_array($to, self::FLOW[$from] ?? [], true);
    }

    /**
     * Lines of a new shipment: [{product_id, quantity, out_inventory_id?}], one line per product.
     *
     * @return array{ok: true, items: list<array{product_id: int, quantity: int, out_inventory_id: ?int}>}|array{ok: false, error: string, message: string}
     */
    public static function normalizeItems(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            return self::fail('items_required', 'Informe ao menos um produto com quantidade.');
        }
        if (count($raw) > self::MAX_ITEMS) {
            return self::fail('too_many_items', 'No máximo ' . self::MAX_ITEMS . ' produtos por envio.');
        }
        $items = [];
        foreach ($raw as $row) {
            $productId = is_array($row) ? self::positiveInt($row['product_id'] ?? null) : null;
            $quantity = is_array($row) ? self::positiveInt($row['quantity'] ?? null) : null;
            if ($productId === null || $quantity === null || $quantity > self::MAX_QUANTITY) {
                return self::fail('invalid_item', 'Cada item precisa de product_id e quantidade inteira maior que zero.');
            }
            if (isset($items[$productId])) {
                return self::fail('duplicated_item', 'Use uma linha por produto.');
            }
            $items[$productId] = ['product_id' => $productId, 'quantity' => $quantity, 'out_inventory_id' => self::positiveInt($row['out_inventory_id'] ?? null)];
        }

        return ['ok' => true, 'items' => array_values($items)];
    }

    /**
     * Stage change: the stage must follow the flow; a received stage needs the received quantities (or none, = all) and
     * becomes "with divergence" when any line differs from what was sent.
     *
     * @param array<int, int> $sent product_id => quantity sent
     * @param mixed $receivedRaw [{product_id, quantity}] or null
     * @return array{ok: true, stage: string, received: array<int, int>}|array{ok: false, error: string, message: string}
     */
    public static function applyStage(string $current, mixed $target, array $sent, mixed $receivedRaw): array
    {
        $target = self::stage($target);
        if ($target === null) {
            return self::fail('invalid_stage', 'Etapa inválida.');
        }
        if (!self::canMove($current, $target)) {
            return self::fail('invalid_transition', 'Não é possível ir de "' . self::STAGES[$current][0] . '" para "' . self::STAGES[$target][0] . '".');
        }
        $received = [];
        if (in_array($target, ['received', 'received_with_divergence'], true)) {
            if ($receivedRaw === null || $receivedRaw === []) {
                $received = $sent;
            } else {
                if (!is_array($receivedRaw) || !array_is_list($receivedRaw)) {
                    return self::fail('invalid_received', 'received deve ser uma lista de {product_id, quantity}.');
                }
                foreach ($receivedRaw as $row) {
                    $productId = is_array($row) ? self::positiveInt($row['product_id'] ?? null) : null;
                    $quantity = is_array($row) && is_int($row['quantity'] ?? null) && $row['quantity'] >= 0 ? $row['quantity'] : null;
                    if ($productId === null || $quantity === null || !isset($sent[$productId])) {
                        return self::fail('invalid_received', 'Recebimento com produto fora do envio ou quantidade inválida.');
                    }
                    $received[$productId] = $quantity;
                }
                foreach ($sent as $productId => $_) {
                    $received[$productId] ??= 0;
                }
            }
            $target = $received == $sent ? 'received' : 'received_with_divergence';
        }

        return ['ok' => true, 'stage' => $target, 'received' => $received];
    }

    /**
     * Receipts Mercado Livre already did (stock operations of type inbound_reception), grouped by day and, when the
     * operation carries one, by the reference of the inbound (external_references). Quantities are what ML credited.
     *
     * @param list<array{inventory_id: string, product_id: ?int, sku: ?string, title: ?string, operations: list<array<string, mixed>>}> $products
     * @return list<array{key: string, date: string, reference: ?string, units: int, products: list<array<string, mixed>>}>
     */
    public static function groupInbound(array $products): array
    {
        $groups = [];
        foreach ($products as $product) {
            foreach ($product['operations'] as $op) {
                if (($op['type'] ?? null) !== 'inbound_reception') {
                    continue;
                }
                $units = (int) ($op['available_delta'] ?? 0) + (int) array_sum(array_map('intval', (array) ($op['not_available_delta'] ?? [])));
                if ($units <= 0) {
                    continue;
                }
                $date = substr((string) ($op['date_created'] ?? ''), 0, 10);
                $reference = null;
                foreach ((array) ($op['references'] ?? []) as $ref) {
                    if (($ref['value'] ?? '') !== '' && preg_match('/inbound|shipment|plan/i', (string) ($ref['type'] ?? '')) === 1) {
                        $reference = (string) $ref['value'];
                        break;
                    }
                }
                $key = $reference !== null ? 'ref:' . $reference : 'day:' . $date;
                $groups[$key] ??= ['key' => $key, 'date' => $date, 'reference' => $reference, 'units' => 0, 'products' => []];
                $groups[$key]['units'] += $units;
                $groups[$key]['date'] = $groups[$key]['date'] === '' || ($date !== '' && $date < $groups[$key]['date']) ? $date : $groups[$key]['date'];
                $pid = $product['inventory_id'];
                $groups[$key]['products'][$pid] ??= ['inventory_id' => $pid, 'product_id' => $product['product_id'], 'sku' => $product['sku'], 'title' => $product['title'], 'units' => 0];
                $groups[$key]['products'][$pid]['units'] += $units;
            }
        }
        foreach ($groups as &$group) {
            $group['products'] = array_values($group['products']);
        }
        unset($group);
        $out = array_values($groups);
        usort($out, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']) ?: strcmp($a['key'], $b['key']));

        return $out;
    }

    private static function positiveInt(mixed $v): ?int
    {
        if (is_string($v) && preg_match('/^[1-9]\d{0,9}$/', $v) === 1) {
            $v = (int) $v;
        }

        return is_int($v) && $v > 0 ? $v : null;
    }

    /** @return array{ok: false, error: string, message: string} */
    private static function fail(string $error, string $message): array
    {
        return ['ok' => false, 'error' => $error, 'message' => $message];
    }
}
