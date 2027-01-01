<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fulfillment;

use ControleOnline\Service\MercadoLivre\MercadoLivreListingStore;
use ControleOnline\Entity\Inventory;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\Status;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullReplenishmentService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fulfillment shipments of the company (ui-logistic#59). A shipment is an `orders` row of type `transfer` (app
 * `Fulfillment`) with one `order_product` line per product going from the company's warehouse (out_inventory) to the
 * marketplace warehouse (in_inventory, type `fulfillment`); stage and marketplace data live in
 * `other_informations.Fulfillment`. No table is created. Mercado Livre has no public API to create an inbound shipment, so
 * the shipment is registered here and scheduled in the marketplace panel; its number is typed in afterwards.
 */
class FulfillmentShipmentService
{
    private const ML_CONTEXT = 'MercadoLivre';
    private const STATUS_PREFIX = 'Envio fulfillment: ';
    private const HISTORY_PAGE = 10;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreFullApi $full,
        private readonly MercadoLivreFullReplenishmentService $replenishment,
        private readonly ExtraDataService $extraDataService,
    ) {
    }

    /**
     * @param array<string, mixed> $payload marketplace, items [{product_id, quantity, out_inventory_id?}], note?, external_code?
     * @return array<string, mixed>
     */
    public function create(People $company, array $payload, ?People $actor = null): array
    {
        $marketplace = FulfillmentShipment::marketplace($payload['marketplace'] ?? null);
        if ($marketplace === null) {
            return self::invalid('invalid_marketplace', 'Marketplace desconhecido.');
        }
        if (!FulfillmentShipment::isAvailable($marketplace)) {
            return self::invalid('marketplace_coming_soon', FulfillmentShipment::MARKETPLACES[$marketplace]['name'] . ' ainda não tem integração: em breve.');
        }
        $normalized = FulfillmentShipment::normalizeItems($payload['items'] ?? null);
        if (!$normalized['ok']) {
            return self::invalid($normalized['error'], $normalized['message']);
        }

        $products = [];
        foreach ($normalized['items'] as $item) {
            $product = $this->entityManager->getRepository(Product::class)->find($item['product_id']);
            if (!$product instanceof Product || (int) $product->getCompany()?->getId() !== (int) $company->getId()) {
                return self::invalid('product_not_found', 'Produto ' . $item['product_id'] . ' não pertence à empresa.');
            }
            $products[$item['product_id']] = $product;
        }
        $inInventory = $this->fullInventory($company);

        $extras = $this->extras($company, $payload, ['logistics' => [], 'invoice' => []]);
        if (!$extras['ok']) {
            return self::invalid($extras['error'], $extras['message']);
        }
        $externalCode = $this->text($payload['external_code'] ?? null, 64);
        $note = $this->text($payload['note'] ?? null, 500);
        $now = new \DateTime();
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $order = new Order();
            $order->setClient($company);
            $order->setProvider($company);
            $order->setPayer($company);
            $order->setOrderType(FulfillmentShipment::ORDER_TYPE);
            $order->setApp(FulfillmentShipment::APP);
            $order->setStatus($this->status('created'));
            $order->setOrderDate($now);
            $order->setAlterDate($now);
            $order->setPrice(0);
            $order->setComments($note);
            if ($externalCode !== null) {
                $order->setExternalCode($externalCode);
            }
            $order->addOtherInformations(FulfillmentShipment::INFO_KEY, [
                'marketplace' => $marketplace,
                'stage' => 'created',
                'created_by' => $actor?->getId(),
                'history' => [['stage' => 'created', 'at' => $now->format('Y-m-d H:i:s')]],
                'received' => null,
                'logistics' => $extras['logistics'],
                'invoice' => $extras['invoice'],
            ]);
            $this->entityManager->persist($order);
            $this->entityManager->flush();

            $lineStatus = $this->lineStatus();
            foreach ($normalized['items'] as $item) {
                $product = $products[$item['product_id']];
                $out = $item['out_inventory_id'] !== null ? $this->companyInventory($item['out_inventory_id'], $company) : $product->getDefaultOutInventory();
                if ($item['out_inventory_id'] !== null && $out === null) {
                    throw new \DomainException('Local de estoque de origem ' . $item['out_inventory_id'] . ' não pertence à empresa.');
                }
                $line = new OrderProduct();
                $line->setOrder($order);
                $line->setProduct($product);
                $line->setQuantity((float) $item['quantity']);
                $line->setPrice(0.0);
                $line->setTotal(0.0);
                if ($out instanceof Inventory) {
                    $line->setOutInventory($out);
                }
                if ($inInventory instanceof Inventory) {
                    $line->setInInventory($inInventory);
                }
                $line->setStatus($lineStatus);
                $this->entityManager->persist($line);
                $order->addOrderProduct($line);
            }
            $this->entityManager->flush();
            $connection->commit();
        } catch (\DomainException $e) {
            $this->rollback($connection);

            return self::invalid('invalid_inventory', $e->getMessage());
        } catch (\Throwable $e) {
            $this->rollback($connection);
            throw $e;
        }

        return ['success' => true, 'shipment' => $this->detail($company, (int) $order->getId())['shipment']];
    }

    /**
     * Stage and marketplace data of a shipment: stage, external_code (number in the marketplace panel), note, received.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(People $company, int $id, array $payload): array
    {
        $order = $this->findOrder($company, $id);
        if (!$order instanceof Order) {
            return ['success' => false, 'error' => 'shipment_not_found', 'message' => 'Envio não encontrado.'];
        }
        $info = $this->info($order);
        $stage = (string) ($info['stage'] ?? 'created');
        $sent = [];
        foreach ($order->getOrderProducts() as $line) {
            $sent[(int) $line->getProduct()->getId()] = (int) $line->getQuantity();
        }

        $extras = $this->extras($company, $payload, [
            'logistics' => is_array($info['logistics'] ?? null) ? $info['logistics'] : [],
            'invoice' => is_array($info['invoice'] ?? null) ? $info['invoice'] : [],
        ]);
        if (!$extras['ok']) {
            return self::invalid($extras['error'], $extras['message']);
        }
        $info['logistics'] = $extras['logistics'];
        $info['invoice'] = $extras['invoice'];
        if (array_key_exists('external_code', $payload)) {
            $order->setExternalCode($this->text($payload['external_code'], 64));
        }
        if (array_key_exists('note', $payload)) {
            $order->setComments($this->text($payload['note'], 500));
        }
        if (isset($payload['stage']) && $payload['stage'] !== $stage) {
            $change = FulfillmentShipment::applyStage($stage, $payload['stage'], $sent, $payload['received'] ?? null);
            if (!$change['ok']) {
                return self::invalid($change['error'], $change['message']);
            }
            $info['stage'] = $change['stage'];
            $info['history'][] = ['stage' => $change['stage'], 'at' => date('Y-m-d H:i:s')];
            if ($change['received'] !== []) {
                $info['received'] = $change['received'];
            }
            $order->setStatus($this->status($change['stage']));
        }
        $order->addOtherInformations(FulfillmentShipment::INFO_KEY, $info);
        $order->setAlterDate(new \DateTime());
        $this->entityManager->flush();

        return ['success' => true, 'shipment' => $this->detail($company, $id)['shipment']];
    }

    /** @return array<string, mixed> */
    public function list(People $company, ?string $marketplace, ?string $bucket, ?string $dateFrom, ?string $dateTo, int $limit = 20, int $offset = 0): array
    {
        $where = ['o.order_type = ?', 'o.app = ?', 'o.client_id = ?'];
        $params = [FulfillmentShipment::ORDER_TYPE, FulfillmentShipment::APP, (int) $company->getId()];
        if ($marketplace !== null) {
            $where[] = 'o.other_informations LIKE ?';
            $params[] = '%"marketplace":"' . $marketplace . '"%';
        }
        if ($bucket !== null) {
            $labels = array_map(fn (string $s): string => self::STATUS_PREFIX . FulfillmentShipment::STAGES[$s][0], FulfillmentShipment::stagesOf($bucket));
            $where[] = 's.status IN (' . implode(',', array_fill(0, count($labels), '?')) . ')';
            array_push($params, ...$labels);
        }
        if ($dateFrom !== null) {
            $where[] = 'o.order_date >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== null) {
            $where[] = 'o.order_date <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $from = 'FROM orders o JOIN status s ON s.id = o.status_id WHERE ' . implode(' AND ', $where);
        $db = $this->db();
        $total = (int) $db->fetchOne('SELECT COUNT(*) ' . $from, $params);
        $rows = $db->fetchAllAssociative(
            'SELECT o.id, o.order_date, o.external_code, o.comments, o.other_informations ' . $from . ' ORDER BY o.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );

        return [
            'success' => true,
            'shipments' => array_map(fn (array $r): array => $this->summary($r, $this->lines($db, (int) $r['id'], false)), $rows),
            'paging' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ];
    }

    /** @return array<string, mixed> */
    public function detail(People $company, int $id): array
    {
        $db = $this->db();
        $row = $db->fetchAssociative(
            'SELECT o.id, o.order_date, o.external_code, o.comments, o.other_informations FROM orders o WHERE o.id = ? AND o.order_type = ? AND o.app = ? AND o.client_id = ?',
            [$id, FulfillmentShipment::ORDER_TYPE, FulfillmentShipment::APP, (int) $company->getId()]
        );
        if ($row === false) {
            return ['success' => false, 'error' => 'shipment_not_found', 'message' => 'Envio não encontrado.'];
        }
        $shipment = $this->summary($row, $this->lines($db, $id, true));
        $shipment['company'] = ['id' => $company->getId(), 'name' => method_exists($company, 'getName') ? $company->getName() : null];

        return ['success' => true, 'shipment' => $shipment];
    }

    /**
     * Mercado Livre replenishment suggestion matched to the company's products (the starting point of a new shipment).
     *
     * @return array<string, mixed>
     */
    public function suggestions(People $company, string $sellerId, int $limit = 20, int $offset = 0): array
    {
        $list = $this->full->listReplenishment($company, $sellerId, 'BR', null, null, max(1, min(50, $limit)), max(0, $offset));
        if (empty($list['success'])) {
            return $list;
        }
        $products = $this->productsBySku($company);
        $rows = [];
        foreach ($list['products'] as $p) {
            $match = $products[strtolower(trim((string) ($p['seller_sku'] ?? '')))] ?? null;
            $rows[] = [
                'product_id' => $match['id'] ?? null,
                'title' => $match['title'] ?? null,
                'sku' => $p['seller_sku'],
                'inventory_id' => $p['inventory_id'],
                'user_product_id' => $p['user_product_id'],
                'in_full' => $p['in_full'],
                'suggested_quantity' => $p['recommendation']['suggested_quantity'] ?? null,
                'shipping_urgency' => $p['stock']['shipping_urgency'] ?? null,
                'total_stock' => $p['stock']['total_stock'] ?? null,
                'deadline' => $p['recommendation']['deadline'] ?? null,
            ];
        }

        return ['success' => true, 'suggestions' => $rows, 'paging' => $list['paging'] ?? null, 'partial' => $list['partial'] ?? false];
    }

    /**
     * Receipts Mercado Livre already registered in Full (stock operations inbound_reception), also for shipments made before this
     * screen existed. At most 60 days per call and HISTORY_PAGE products per call (one Mercado Livre call per product): the
     * caller pages with next_offset. Receipts are grouped by the inbound reference or, without one, by day.
     *
     * @return array<string, mixed>
     */
    public function mercadoLivreHistory(People $company, string $sellerId, ?string $dateFrom, ?string $dateTo, int $offset = 0): array
    {
        $list = $this->full->listReplenishment($company, $sellerId, 'BR', null, null, self::HISTORY_PAGE, max(0, $offset));
        if (empty($list['success'])) {
            return $list;
        }
        $bySku = $this->productsBySku($company);
        $collected = [];
        $errors = [];
        $period = null;
        foreach ($list['products'] as $p) {
            if (empty($p['inventory_id'])) {
                continue;
            }
            $ops = $this->full->listOperations($company, $sellerId, (string) $p['inventory_id'], $dateFrom, $dateTo, 'inbound_reception', 1000, null);
            if (empty($ops['success'])) {
                if (in_array($ops['error'] ?? '', ['invalid_dates', 'period_too_old', 'period_too_long'], true)) {
                    return $ops;
                }
                $errors[] = ['inventory_id' => $p['inventory_id'], 'error' => $ops['error'] ?? 'unknown'];
                continue;
            }
            $period ??= $ops['period'];
            $match = $bySku[strtolower(trim((string) ($p['seller_sku'] ?? '')))] ?? null;
            $collected[] = ['inventory_id' => (string) $p['inventory_id'], 'product_id' => $match['id'] ?? null, 'sku' => $p['seller_sku'], 'title' => $match['title'] ?? null, 'operations' => $ops['operations']];
        }
        $total = (int) ($list['paging']['total'] ?? 0);
        $next = $offset + self::HISTORY_PAGE;

        return [
            'success' => true,
            'period' => $period,
            'receipts' => FulfillmentShipment::groupInbound($collected),
            'next_offset' => $next < $total ? $next : null,
            'errors' => $errors,
            'notes' => ['Histórico lido das operações de estoque do Full (inbound_reception): o ML não expõe a lista de envios de reposição por API.'],
        ];
    }

    /**
     * Box label scanned at the display/packing station (FULL-<shipment>-<n>-<total>): the shipment of that box, which
     * box it is ("1 de 2") and the transfer NF-e to print with it (api-platform-integration#534).
     *
     * @return array<string, mixed>
     */
    public function scan(People $company, mixed $code): array
    {
        $parsed = FulfillmentShipment::parseVolumeCode($code);
        if ($parsed === null) {
            return self::invalid('invalid_volume_code', 'Etiqueta de volume inválida (esperado FULL-<envio>-<volume>-<total>).');
        }
        $detail = $this->detail($company, $parsed['shipment_id']);
        if (empty($detail['success'])) {
            return $detail;
        }
        $shipment = $detail['shipment'];
        $declared = (int) ($shipment['logistics']['volumes'] ?? 0);
        if ($declared !== $parsed['total']) {
            return ['success' => false, 'error' => 'volume_outdated', 'message' => 'Etiqueta de ' . $parsed['total'] . ' volumes, mas o envio tem ' . $declared . ': reimprima as etiquetas.', 'shipment' => $shipment];
        }

        return [
            'success' => true,
            'volume' => ['number' => $parsed['number'], 'total' => $parsed['total'], 'label' => $parsed['number'] . ' de ' . $parsed['total']],
            'shipment' => $shipment,
        ];
    }

    /**
     * Validated logistics and transfer NF-e of a payload merged over the current ones (a null value clears a key).
     * Linked files must belong to the company.
     *
     * @param array<string, mixed> $payload
     * @param array{logistics: array<string, mixed>, invoice: array<string, mixed>} $current
     * @return array{ok: true, logistics: array<string, mixed>, invoice: array<string, mixed>}|array{ok: false, error: string, message: string}
     */
    private function extras(People $company, array $payload, array $current): array
    {
        $out = $current;
        foreach (['logistics' => 'normalizeLogistics', 'invoice' => 'normalizeInvoice'] as $key => $normalizer) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $result = FulfillmentShipment::$normalizer($payload[$key]);
            if (!$result['ok']) {
                return $result;
            }
            foreach ($result[$key] as $field => $value) {
                if ($value === null) {
                    unset($out[$key][$field]);
                    continue;
                }
                if (str_ends_with((string) $field, '_file_id') && !$this->companyFile((int) $value, $company)) {
                    return ['ok' => false, 'error' => 'invalid_invoice', 'message' => 'Arquivo ' . $value . ' não pertence à empresa.'];
                }
                $out[$key][$field] = $value;
            }
        }

        return ['ok' => true] + $out;
    }

    private function companyFile(int $fileId, People $company): bool
    {
        return (int) $this->db()->fetchOne('SELECT people_id FROM files WHERE id = ?', [$fileId]) === (int) $company->getId();
    }

    private function findOrder(People $company, int $id): ?Order
    {
        $order = $this->entityManager->getRepository(Order::class)->find($id);

        return $order instanceof Order
            && $order->getOrderType() === FulfillmentShipment::ORDER_TYPE
            && $order->getApp() === FulfillmentShipment::APP
            && (int) $order->getClient()?->getId() === (int) $company->getId()
            ? $order : null;
    }

    /** @return array<string, mixed> */
    private function info(Order $order): array
    {
        $all = $order->getOtherInformations();
        $info = is_array($all) && is_array($all[FulfillmentShipment::INFO_KEY] ?? null) ? $all[FulfillmentShipment::INFO_KEY] : [];
        $info['history'] = is_array($info['history'] ?? null) ? $info['history'] : [];

        return $info;
    }

    /** @param array<string, mixed> $row @param list<array<string, mixed>> $lines @return array<string, mixed> */
    private function summary(array $row, array $lines): array
    {
        $all = json_decode((string) ($row['other_informations'] ?? ''), true);
        $info = is_array($all) && is_array($all[FulfillmentShipment::INFO_KEY] ?? null) ? $all[FulfillmentShipment::INFO_KEY] : [];
        $stage = FulfillmentShipment::stage($info['stage'] ?? null) ?? 'created';
        $received = is_array($info['received'] ?? null) ? $info['received'] : null;
        $units = 0;
        $receivedUnits = 0;
        foreach ($lines as &$line) {
            $units += $line['quantity'];
            $line['received_quantity'] = $received === null ? null : (int) ($received[$line['product_id']] ?? 0);
            $receivedUnits += (int) $line['received_quantity'];
        }
        unset($line);
        $marketplace = FulfillmentShipment::marketplace($info['marketplace'] ?? null) ?? 'mercadolivre';
        $logistics = is_array($info['logistics'] ?? null) ? $info['logistics'] : [];
        $invoice = is_array($info['invoice'] ?? null) ? $info['invoice'] : [];

        return [
            'id' => (int) $row['id'],
            'marketplace' => $marketplace,
            'marketplace_name' => FulfillmentShipment::MARKETPLACES[$marketplace]['name'],
            'external_code' => $row['external_code'] !== null && $row['external_code'] !== '' ? (string) $row['external_code'] : null,
            'date' => $row['order_date'],
            'stage' => $stage,
            'stage_label' => FulfillmentShipment::STAGES[$stage][0],
            'bucket' => FulfillmentShipment::bucket($stage),
            'note' => $row['comments'],
            'products' => count($lines),
            'units' => $units,
            'received_units' => $received === null ? null : $receivedUnits,
            'destination' => $lines[0]['in_inventory_name'] ?? null,
            'history' => $info['history'] ?? [],
            'logistics' => $logistics,
            'transport_label' => isset($logistics['transport']) ? (FulfillmentShipment::TRANSPORTS[$logistics['transport']] ?? null) : null,
            'invoice' => $invoice,
            'term' => is_array($info['term'] ?? null) ? $info['term'] : null,
            'volume_labels' => FulfillmentShipment::volumeLabels((int) $row['id'], isset($logistics['volumes']) ? (int) $logistics['volumes'] : null),
            'items' => $lines,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function lines(Connection $db, int $orderId, bool $withMarketplaceCodes): array
    {
        $rows = $db->fetchAllAssociative(
            'SELECT op.product_id, op.quantity, p.product AS title, p.sku, oi.inventory AS out_inventory_name, ii.inventory AS in_inventory_name
               FROM order_product op JOIN product p ON p.id = op.product_id
               LEFT JOIN inventory oi ON oi.id = op.out_inventory_id LEFT JOIN inventory ii ON ii.id = op.in_inventory_id
              WHERE op.order_id = ? ORDER BY op.id',
            [$orderId]
        );
        $out = [];
        foreach ($rows as $r) {
            $line = [
                'product_id' => (int) $r['product_id'],
                'title' => $r['title'],
                'sku' => $r['sku'],
                'quantity' => (int) round((float) $r['quantity']),
                'out_inventory_name' => $r['out_inventory_name'],
                'in_inventory_name' => $r['in_inventory_name'],
            ];
            if ($withMarketplaceCodes) {
                $line['inventory_id'] = $this->extra((int) $r['product_id'], 'inventory_id');
                $line['user_product_id'] = $this->extra((int) $r['product_id'], 'user_product_id');
                $line['listing_id'] = $this->extra((int) $r['product_id'], 'id');
                if ($line['inventory_id'] === null) {
                    $line = $this->fullListingCodes((int) $r['product_id'], $line);
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    /** Codes of the additional listing of the product that is in Full, when its own one is not (app-community#2343). */
    private function fullListingCodes(int $productId, array $line): array
    {
        $store = new MercadoLivreListingStore($this->entityManager);
        foreach ($store->itemsByProduct($productId) as $itemId) {
            $data = $store->data($productId, $itemId) ?? [];
            if (!empty($data['inventory_id'])) {
                return ['inventory_id' => $data['inventory_id'], 'user_product_id' => $data['user_product_id'] ?? null, 'listing_id' => $itemId] + $line;
            }
        }

        return $line;
    }

    private function extra(int $productId, string $field): ?string
    {
        $v = trim((string) ($this->extraDataService->getExtraDataValue(self::ML_CONTEXT, 'Product', $productId, $field) ?? ''));

        return $v === '' ? null : $v;
    }

    /** @return array<string, array{id: int, title: string}> lower-cased SKU => product */
    private function productsBySku(People $company): array
    {
        $map = [];
        foreach ($this->db()->fetchAllAssociative("SELECT id, product, sku FROM product WHERE company_id = ? AND sku IS NOT NULL AND sku <> ''", [(int) $company->getId()]) as $r) {
            $map[strtolower(trim((string) $r['sku']))] = ['id' => (int) $r['id'], 'title' => (string) $r['product']];
        }

        return $map;
    }

    private function fullInventory(People $company): ?Inventory
    {
        $id = $this->replenishment->fullInventoryId($company);

        return $this->entityManager->getRepository(Inventory::class)->find($id);
    }

    private function companyInventory(int $id, People $company): ?Inventory
    {
        $inventory = $this->entityManager->getRepository(Inventory::class)->find($id);

        return $inventory instanceof Inventory && (int) $inventory->getPeople()?->getId() === (int) $company->getId() ? $inventory : null;
    }

    private function status(string $stage): Status
    {
        [$label, $real] = FulfillmentShipment::STAGES[$stage];

        return $this->discoverStatus($real, self::STATUS_PREFIX . $label, 'order');
    }

    private function lineStatus(): Status
    {
        return $this->discoverStatus('open', 'open', 'order_product');
    }

    private function discoverStatus(string $real, string $label, string $context): Status
    {
        $repository = $this->entityManager->getRepository(Status::class);
        $status = $repository->findOneBy(['status' => $label, 'context' => $context]) ?? ($context === 'order_product' ? $repository->findOneBy(['realStatus' => $real, 'context' => $context]) : null);
        if ($status instanceof Status) {
            return $status;
        }
        $status = new Status();
        $status->setRealStatus($real);
        $status->setStatus($label);
        $status->setContext($context);
        $status->setVisibility('public');
        $status->setNotify(0);
        $status->setSystem(0);
        $status->setColor('');
        $this->entityManager->persist($status);
        $this->entityManager->flush();

        return $status;
    }

    private function text(mixed $v, int $max): ?string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function db(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function rollback(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }

    /** @return array{success: false, error: string, message: string} */
    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }
}
