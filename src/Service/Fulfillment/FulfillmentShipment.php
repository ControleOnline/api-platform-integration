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
    public const MAX_VOLUMES = 500;
    public const VOLUME_PREFIX = 'FULL';

    /** How the boxes reach the marketplace warehouse (api-platform-integration#534). */
    public const TRANSPORTS = [
        'marketplace_pickup' => 'Coleta do marketplace',
        'own_delivery' => 'Envio próprio até o centro',
    ];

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
        'awaiting_pickup' => ['Aguardando coleta', 'pending', self::BUCKET_IN_PROGRESS],
        'in_transit' => ['Em trânsito', 'pending', self::BUCKET_IN_PROGRESS],
        'awaiting_receipt' => ['Aguardando recebimento', 'pending', self::BUCKET_IN_PROGRESS],
        'received' => ['Recebido', 'closed', self::BUCKET_PROCESSED],
        'received_with_divergence' => ['Recebido com divergência', 'closed', self::BUCKET_PROCESSED],
        'canceled' => ['Cancelado', 'canceled', self::BUCKET_PROCESSED],
    ];

    private const FLOW = [
        'created' => ['preparing', 'awaiting_pickup', 'in_transit', 'awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
        'preparing' => ['awaiting_pickup', 'in_transit', 'awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
        'awaiting_pickup' => ['in_transit', 'awaiting_receipt', 'received', 'received_with_divergence', 'canceled'],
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

    /**
     * Logistics of the shipment (api-platform-integration#534): pickup date and window, destination center, transport
     * and number of boxes. Only the keys present are validated and returned; an empty value clears the key.
     *
     * @return array{ok: true, logistics: array<string, mixed>}|array{ok: false, error: string, message: string}
     */
    public static function normalizeLogistics(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            return self::fail('invalid_logistics', 'logistics deve ser um objeto.');
        }
        $out = [];
        foreach ($raw as $key => $value) {
            $empty = $value === null || (is_string($value) && trim($value) === '');
            switch ($key) {
                case 'pickup_date':
                    if (!$empty && !self::isDate($value)) {
                        return self::fail('invalid_logistics', 'Data da coleta deve ser AAAA-MM-DD.');
                    }
                    $out[$key] = $empty ? null : $value;
                    break;
                case 'pickup_window':
                case 'destination_center':
                case 'origin':
                    $out[$key] = $empty ? null : mb_substr(trim((string) (is_scalar($value) ? $value : '')), 0, 120);
                    break;
                case 'transport':
                    if (!$empty && !isset(self::TRANSPORTS[$value])) {
                        return self::fail('invalid_logistics', 'Transporte deve ser marketplace_pickup ou own_delivery.');
                    }
                    $out[$key] = $empty ? null : $value;
                    break;
                case 'volumes':
                    $volumes = self::positiveInt($value);
                    if (!$empty && ($volumes === null || $volumes > self::MAX_VOLUMES)) {
                        return self::fail('invalid_logistics', 'Volumes deve ser um inteiro de 1 a ' . self::MAX_VOLUMES . '.');
                    }
                    $out[$key] = $empty ? null : $volumes;
                    break;
                default:
                    return self::fail('invalid_logistics', 'Campo de logística desconhecido: ' . $key . '.');
            }
        }

        return ['ok' => true, 'logistics' => $out];
    }

    /**
     * Transfer NF-e linked to the shipment: number, series, access key (44 digits with a valid check digit), protocol,
     * issue date, XML/PDF files and the marketplace entry authorization. The ERP links the note; it does not issue it here.
     *
     * @return array{ok: true, invoice: array<string, mixed>}|array{ok: false, error: string, message: string}
     */
    public static function normalizeInvoice(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            return self::fail('invalid_invoice', 'invoice deve ser um objeto.');
        }
        $out = [];
        foreach ($raw as $key => $value) {
            $empty = $value === null || (is_string($value) && trim($value) === '');
            $text = is_scalar($value) ? preg_replace('/\s+/', '', (string) $value) : '';
            switch ($key) {
                case 'number':
                case 'series':
                    if (!$empty && preg_match('/^\d{1,9}$/', $text) !== 1) {
                        return self::fail('invalid_invoice', 'Número e série da NF-e são só dígitos.');
                    }
                    $out[$key] = $empty ? null : (ltrim($text, '0') ?: '0');
                    break;
                case 'key':
                    if (!$empty && !self::validAccessKey($text)) {
                        return self::fail('invalid_invoice', 'Chave da NF-e inválida (44 dígitos com dígito verificador).');
                    }
                    $out[$key] = $empty ? null : $text;
                    break;
                case 'protocol':
                    if (!$empty && preg_match('/^\d{6,20}$/', $text) !== 1) {
                        return self::fail('invalid_invoice', 'Protocolo da NF-e são de 6 a 20 dígitos.');
                    }
                    $out[$key] = $empty ? null : $text;
                    break;
                case 'issued_at':
                    if (!$empty && !self::isDate($value)) {
                        return self::fail('invalid_invoice', 'Data de emissão deve ser AAAA-MM-DD.');
                    }
                    $out[$key] = $empty ? null : $value;
                    break;
                case 'xml_file_id':
                case 'pdf_file_id':
                case 'entry_authorization_file_id':
                    $id = self::positiveInt($value);
                    if (!$empty && $id === null) {
                        return self::fail('invalid_invoice', $key . ' deve ser o id de um arquivo.');
                    }
                    $out[$key] = $empty ? null : $id;
                    break;
                case 'entry_authorization':
                    $out[$key] = $empty ? null : mb_substr(trim((string) (is_scalar($value) ? $value : '')), 0, 60);
                    break;
                default:
                    return self::fail('invalid_invoice', 'Campo da NF-e desconhecido: ' . $key . '.');
            }
        }

        return ['ok' => true, 'invoice' => $out];
    }

    /** NF-e access key: 44 digits, the last one is the mod-11 check digit (weights 2..9 from the right). */
    public static function validAccessKey(string $key): bool
    {
        if (preg_match('/^\d{44}$/', $key) !== 1) {
            return false;
        }
        $sum = 0;
        $weight = 2;
        for ($i = 42; $i >= 0; $i--) {
            $sum += (int) $key[$i] * $weight;
            $weight = $weight === 9 ? 2 : $weight + 1;
        }
        $dv = 11 - ($sum % 11);

        return ($dv >= 10 ? 0 : $dv) === (int) $key[43];
    }

    /**
     * Scannable box labels of a shipment: FULL-<shipment>-<n>-<total>, shown as "n de total".
     *
     * @return list<array{number: int, total: int, code: string, label: string}>
     */
    public static function volumeLabels(int $shipmentId, ?int $volumes): array
    {
        $total = $volumes !== null && $volumes > 0 ? min($volumes, self::MAX_VOLUMES) : 0;
        $out = [];
        for ($n = 1; $n <= $total; $n++) {
            $out[] = ['number' => $n, 'total' => $total, 'code' => self::VOLUME_PREFIX . '-' . $shipmentId . '-' . $n . '-' . $total, 'label' => $n . ' de ' . $total];
        }

        return $out;
    }

    /** @return array{shipment_id: int, number: int, total: int}|null code of a box label (case and spaces ignored) */
    public static function parseVolumeCode(mixed $code): ?array
    {
        $code = is_string($code) ? strtoupper(preg_replace('/\s+/', '', $code) ?? '') : '';
        if (preg_match('/^' . self::VOLUME_PREFIX . '-([1-9]\d{0,9})-([1-9]\d{0,3})-([1-9]\d{0,3})$/', $code, $m) !== 1) {
            return null;
        }
        [$id, $n, $total] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        return $n <= $total && $total <= self::MAX_VOLUMES ? ['shipment_id' => $id, 'number' => $n, 'total' => $total] : null;
    }

    private static function isDate(mixed $v): bool
    {
        if (!is_string($v) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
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
