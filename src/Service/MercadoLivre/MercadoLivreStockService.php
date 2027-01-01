<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Inventory;
use ControleOnline\Service\Dropshipping\DropshippingSupplierService;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\FileService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mercado Livre stock in the ERP (api-platform-integration#175).
 *
 * - The company links its ERP warehouses to the ML stock types: "own" (listings that are not Full: Flex, agency,
 *   collection) and "fulfillment" (Full, kept in the ML warehouses).
 * - The initial load reads the quantities from ML and writes them in those warehouses. It can be run again from
 *   the integration screen and every run becomes the new mark: only sales created after it move stock.
 * - From then on each ML sale takes the stock out of the warehouse of its logistic type, once per order item,
 *   and a cancellation or return puts it back in the same warehouse.
 * - The Full warehouse also follows ML every hour (reconcileFulfillment, #694): units enter and leave the ML
 *   warehouses (inbound, transfer, withdrawal, loss) with no ERP event, so the sales alone are not enough there.
 * - While "marketplace-stock-master" is "mercadolivre" (default) the ERP never sends stock to ML.
 */
class MercadoLivreStockService
{
    public const CONFIG_INVENTORIES = 'mercado-livre-stock-inventories';
    public const CONFIG_LOAD = 'mercado-livre-stock-load';
    public const CONFIG_SNAPSHOT = 'mercado-livre-stock-snapshot';
    public const CONFIG_FULL_RECONCILE = 'mercado-livre-stock-full-reconcile';
    public const CONFIG_STOCK_MASTER = 'marketplace-stock-master';
    public const FULL_RECONCILE_INTERVAL_SECONDS = 3600;
    private const FULL_RECENT_SALE_SECONDS = 1800;
    private const FULL_STOCK_INTERVAL_US = 200000;
    public const MASTER_MARKETPLACE = 'mercadolivre';
    public const MASTER_ERP = 'erp';

    private const CONTEXT = 'MercadoLivre';
    private const MULTIGET_SIZE = 20;
    private const USER_PRODUCT_STOCK_INTERVAL_US = 650000;
    private const OWN_INVENTORY_NAME = 'Galpão';
    private const FULL_INVENTORY_NAME = 'Full Mercado Livre';
    private const FIELD_OUT = 'stock_out_inventory';
    private const FIELD_RESTORED = 'stock_restored';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ConfigService $configService,
        private readonly ExtraDataService $extraDataService,
        private readonly FileService $fileService,
        private readonly DropshippingSupplierService $dropshipping,
    ) {}

    /** Warehouses of the company, the current link and the last load, for the integration screen. */
    public function getSetup(People $company): array
    {
        return [
            'inventories' => $this->listInventories($company),
            'mapping' => $this->getMapping($company),
            'last_load' => $this->getLastLoad($company),
            'stock_master' => $this->getStockMaster($company),
        ];
    }

    /**
     * @param array{own_inventory_id?: mixed, fulfillment_inventory_id?: mixed, create_own?: mixed, create_fulfillment?: mixed} $payload
     */
    public function saveMapping(People $company, array $payload): array
    {
        $own = $this->truthy($payload['create_own'] ?? false)
            ? $this->createInventory($company, self::OWN_INVENTORY_NAME, 'sales')
            : $this->companyInventoryId($company, $payload['own_inventory_id'] ?? null);
        $full = $this->truthy($payload['create_fulfillment'] ?? false)
            ? $this->createInventory($company, self::FULL_INVENTORY_NAME, 'fulfillment')
            : $this->companyInventoryId($company, $payload['fulfillment_inventory_id'] ?? null);

        if ($own === null || $full === null) {
            return ['success' => false, 'error' => 'invalid_inventory'];
        }
        if ($own === $full) {
            return ['success' => false, 'error' => 'same_inventory'];
        }

        $this->writeConfig($company, self::CONFIG_INVENTORIES, ['own' => $own, 'fulfillment' => $full]);

        return ['success' => true] + $this->getSetup($company);
    }

    /** What a load would change, without writing anything. */
    public function preview(People $company): array
    {
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            return ['success' => false, 'error' => 'missing_mapping'];
        }

        $rows = $this->buildRows($company, $mapping);
        if (isset($rows['error'])) {
            return ['success' => false, 'error' => $rows['error']];
        }

        $linkedItems = [];
        foreach ($rows as $row) {
            foreach (explode(',', (string) $row['item_id']) as $itemId) {
                $linkedItems[$itemId] = true;
            }
        }

        return ['success' => true, 'mapping' => $mapping, 'unlinked_listings' => $this->countUnlinkedListings($company, count($linkedItems))]
            + $this->summarize($rows);
    }

    /** Writes the ML quantities in the linked warehouses and makes now the mark for the sales stock moves. */
    public function apply(People $company, ?People $by = null): array
    {
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            return ['success' => false, 'error' => 'missing_mapping'];
        }

        $rows = $this->buildRows($company, $mapping);
        if (isset($rows['error'])) {
            return ['success' => false, 'error' => $rows['error']];
        }

        // Snapshot of the ERP quantities before the load (product, listing, warehouse, ERP before, ML), kept as a
        // file of the company; the config points to the last one.
        $loadedAt = date('Y-m-d H:i:s');
        $snapshot = (string) json_encode([
            'taken_at' => $loadedAt,
            'columns' => ['product_id', 'item_id', 'inventory_id', 'erp_quantity_before', 'ml_quantity'],
            'rows' => array_map(static fn (array $r): array => [
                $r['product_id'], $r['item_id'], $r['inventory_id'], $r['erp_quantity'], $r['ml_quantity'],
            ], $rows),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $snapshotFile = $this->fileService->addFile($company, $snapshot, 'import', 'ml-stock-snapshot-' . date('YmdHis') . '.json', 'text', 'json');
        $this->writeConfig($company, self::CONFIG_SNAPSHOT, ['taken_at' => $loadedAt, 'file_id' => $snapshotFile->getId()]);

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            foreach ($rows as $row) {
                $connection->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum, external_stock)
                     VALUES (:inventory, :product, :quantity, 0, 0, 0, 0, 0, :external)
                     ON DUPLICATE KEY UPDATE available = VALUES(available), external_stock = COALESCE(VALUES(external_stock), external_stock)',
                    [
                        'inventory' => $row['inventory_id'],
                        'product' => $row['product_id'],
                        'quantity' => $row['ml_quantity'],
                        'external' => $row['type'] === 'fulfillment' ? $row['ml_quantity'] : null,
                    ]
                );
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        $summary = $this->summarize($rows);
        $this->writeConfig($company, self::CONFIG_LOAD, [
            'loaded_at' => $loadedAt,
            'by_people_id' => $by?->getId(),
            'by_name' => $by?->getName(),
            'products' => $summary['products'],
            'changed' => $summary['changed'],
            'units' => $summary['units'],
            'snapshot_file_id' => $snapshotFile->getId(),
        ]);

        return ['success' => true, 'loaded_at' => $loadedAt, 'snapshot_file_id' => $snapshotFile->getId()] + $summary;
    }

    /**
     * Writes the ML quantities only for the given products (e.g. the main products of a merge: the ML balance is the
     * truth). Snapshot of the ERP quantities before, as a company file. Does not touch the last-load mark.
     *
     * @param list<int> $productIds
     */
    public function applyForProducts(People $company, array $productIds, bool $dryRun = false): array
    {
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            return ['success' => false, 'error' => 'missing_mapping'];
        }
        $rows = $this->buildRows($company, $mapping);
        if (isset($rows['error'])) {
            return ['success' => false, 'error' => $rows['error']];
        }
        $ids = array_map('intval', $productIds);
        $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array((int) $r['product_id'], $ids, true)));
        $changes = array_map(static fn (array $r): array => [
            'product_id' => $r['product_id'], 'item_id' => $r['item_id'], 'type' => $r['type'], 'erp_before' => $r['erp_quantity'], 'ml' => $r['ml_quantity'],
        ], $rows);
        if ($dryRun || $rows === []) {
            return ['success' => true, 'dry_run' => $dryRun, 'rows' => $changes];
        }
        $snapshot = $this->fileService->addFile($company, (string) json_encode(['taken_at' => date('Y-m-d H:i:s'), 'rows' => $changes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'import', 'ml-stock-merge-snapshot-' . date('YmdHis') . '.json', 'text', 'json');
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            foreach ($rows as $row) {
                $connection->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum, external_stock)
                     VALUES (:inventory, :product, :quantity, 0, 0, 0, 0, 0, :external)
                     ON DUPLICATE KEY UPDATE available = VALUES(available), external_stock = COALESCE(VALUES(external_stock), external_stock)',
                    ['inventory' => $row['inventory_id'], 'product' => $row['product_id'], 'quantity' => $row['ml_quantity'], 'external' => $row['type'] === 'fulfillment' ? $row['ml_quantity'] : null]
                );
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['success' => true, 'dry_run' => false, 'snapshot_file_id' => $snapshot->getId(), 'rows' => $changes];
    }

    /**
     * Stock move of one ML order (called on every import, webhook and reconciliation; idempotent): sets the
     * warehouse of each item by logistic type, takes the stock out once when the order is sold after the last
     * load, and puts it back in the same warehouse once when the order is cancelled or returned.
     */
    public function applyOrderStock(Order $order, array $shipment): void
    {
        $company = $order->getProvider();
        if (!$company instanceof People) {
            return;
        }
        // Dropshipping items (api-platform-integration#533): marked with the supplier warehouse and left out of the
        // own/Full stock move below; the supplier stock is only changed by the supplier sync.
        $dropshipped = $this->dropshipping->markOrder($order);
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            if ($dropshipped !== []) {
                $this->entityManager->flush();
            }
            return;
        }

        $type = self::warehouseKind($shipment['logistic_type'] ?? null);
        $inventoryId = (int) $mapping[$type];
        $loadedAt = strtotime((string) ($this->getLastLoad($company)['loaded_at'] ?? '')) ?: null;
        $orderDate = $order->getOrderDate() instanceof \DateTimeInterface ? $order->getOrderDate()->getTimestamp() : null;
        $realStatus = strtolower((string) $order->getStatus()?->getRealStatus());
        // "Not delivered" is pending since #349, but its items already left the warehouse.
        if (in_array(strtolower((string) $order->getStatus()?->getStatus()), MercadoLivreOrderStatus::SOLD_LABELS, true) && $realStatus !== 'canceled') {
            $realStatus = 'closed';
        }
        $counts = $loadedAt !== null && $orderDate !== null && $orderDate >= $loadedAt;

        $this->recordWarehouse($order, $shipment, $type, $inventoryId);

        foreach ($order->getOrderProducts() as $orderProduct) {
            if (!$orderProduct instanceof OrderProduct || !$orderProduct->getId()) {
                continue;
            }
            $id = (int) $orderProduct->getId();
            if (isset($dropshipped[$id])) {
                continue;
            }
            $out = (int) ($this->extraValue($id, self::FIELD_OUT) ?? 0);

            if ($out === 0 && (int) ($orderProduct->getOutInventory()?->getId() ?? 0) !== $inventoryId) {
                $inventory = $this->entityManager->find(Inventory::class, $inventoryId);
                if ($inventory instanceof Inventory) {
                    $orderProduct->setOutInventory($inventory);
                }
            }

            if (!$counts || $orderProduct->getProduct() === null) {
                continue;
            }

            $quantity = (float) $orderProduct->getQuantity();
            $productId = (int) $orderProduct->getProduct()->getId();
            $restored = $out !== 0 && $this->extraValue($id, self::FIELD_RESTORED) !== null;
            $move = self::decideMove($realStatus, $inventoryId, $out, $restored);
            if ($move === 'out') {
                // Full never goes below zero: ML only sells what it has there (api-platform-integration#694).
                $this->moveStock($inventoryId, $productId, -$quantity, $type === 'fulfillment');
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'OrderProduct', $id, self::FIELD_OUT, (string) $inventoryId, 'text', 'mercadolivre');
            } elseif ($move === 'restore') {
                $this->moveStock($out, $productId, $quantity);
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'OrderProduct', $id, self::FIELD_RESTORED, date('c'), 'text', 'mercadolivre');
            }
        }

        $this->entityManager->flush();
    }

    /**
     * Keeps on the shipment summary the warehouse the sale ships from (#406), so the order list can show it next to
     * the status. Only when the shipment summary exists; written when it changes.
     */
    private function recordWarehouse(Order $order, array $shipment, string $kind, int $inventoryId): void
    {
        $inventory = $inventoryId > 0 ? $this->entityManager->find(Inventory::class, $inventoryId) : null;
        if ($shipment === [] || !$inventory instanceof Inventory) {
            return;
        }
        $name = trim((string) $inventory->getInventory());
        $current = $shipment['warehouse'] ?? null;
        if (is_array($current) && (int) ($current['id'] ?? 0) === $inventoryId && ($current['name'] ?? '') === $name && ($current['kind'] ?? '') === $kind) {
            return;
        }
        $order->addOtherInformations(
            MercadoLivreShipmentSummary::ORDER_KEY,
            MercadoLivreShipmentSummary::withWarehouse($shipment, $inventoryId, $name, $kind)
        );
    }

    /**
     * Warehouse of the ML sales imported before the stock load (api-platform-integration#500): applyOrderStock only
     * writes out_inventory when an order goes through the refresh again, and the old (delivered) sales never do, so
     * the movement history showed them without a place. Fills ONLY the empty out_inventory of ML sale items dated
     * before the stock load, by the same logistic type rule (Full → fulfillment warehouse, the rest → own). It never
     * moves stock and never writes the stock-out markers: it is the place of the history, not a stock-out.
     * Without the stock load (no loaded_at) nothing is a "before", so nothing is filled.
     *
     * @return array<string, mixed>
     */
    public function backfillOutInventory(People $company, bool $dryRun = true): array
    {
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            return ['success' => false, 'error' => 'no_inventory_mapping'];
        }
        $loadedAt = (string) ($this->getLastLoad($company)['loaded_at'] ?? '');
        if ($loadedAt === '' || strtotime($loadedAt) === false) {
            return ['success' => false, 'error' => 'no_stock_load'];
        }
        $before = date('Y-m-d H:i:s', (int) strtotime($loadedAt));

        $rows = $this->connection()->fetchAllAssociative(
            "SELECT op.id, JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreShipment.logistic_type')) AS logistic_type
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             WHERE o.provider_id = :company AND o.app = 'MercadoLivre' AND o.order_type = 'sale'
               AND op.out_inventory_id IS NULL AND o.order_date < :before
             ORDER BY op.id",
            ['company' => (int) $company->getId(), 'before' => $before]
        );

        $plan = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $logisticType = $row['logistic_type'] ?? null;
            if ($logisticType === null || $logisticType === '' || $logisticType === 'null') {
                $skipped++;
                continue;
            }
            $inventoryId = (int) $mapping[self::warehouseKind((string) $logisticType)];
            if ($inventoryId > 0) {
                $plan[$inventoryId][] = (int) $row['id'];
            }
        }

        $summary = [
            'success' => true,
            'dry_run' => $dryRun,
            'before' => $before,
            'mapping' => $mapping,
            'items' => array_sum(array_map('count', $plan)),
            'by_inventory' => array_map('count', $plan),
            'skipped_without_shipment' => $skipped,
        ];
        if ($dryRun || $plan === []) {
            return $summary;
        }

        $file = $this->fileService->addFile(
            $company,
            (string) json_encode(['company_id' => (int) $company->getId(), 'filled_at' => date('Y-m-d H:i:s'), 'before' => $before, 'by_inventory' => $plan], JSON_UNESCAPED_SLASHES),
            'import',
            'ml-out-inventory-backfill-' . date('YmdHis') . '.json',
            'text',
            'json'
        );

        $connection = $this->connection();
        $updated = 0;
        $connection->beginTransaction();
        try {
            foreach ($plan as $inventoryId => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $updated += (int) $connection->executeStatement(
                        'UPDATE order_product SET out_inventory_id = :inventory WHERE out_inventory_id IS NULL AND id IN (:ids)',
                        ['inventory' => $inventoryId, 'ids' => $chunk],
                        ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
                    );
                }
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $summary + ['updated' => $updated, 'backup_file_id' => $file->getId()];
    }

    /** Undoes backfillOutInventory from its backup file: empties again only the rows that still hold the filled warehouse. */
    public function revertOutInventoryBackfill(People $company, int $fileId): array
    {
        $file = $this->entityManager->find(\ControleOnline\Entity\File::class, $fileId);
        $backup = $file instanceof \ControleOnline\Entity\File ? json_decode((string) $file->getContent(true), true) : null;
        if (!is_array($backup) || (int) ($backup['company_id'] ?? 0) !== (int) $company->getId() || !is_array($backup['by_inventory'] ?? null)) {
            return ['success' => false, 'error' => 'backup_not_found'];
        }

        $connection = $this->connection();
        $reverted = 0;
        $connection->beginTransaction();
        try {
            foreach ($backup['by_inventory'] as $inventoryId => $ids) {
                foreach (array_chunk(array_map('intval', (array) $ids), 500) as $chunk) {
                    $reverted += (int) $connection->executeStatement(
                        'UPDATE order_product SET out_inventory_id = NULL WHERE out_inventory_id = :inventory AND id IN (:ids)',
                        ['inventory' => (int) $inventoryId, 'ids' => $chunk],
                        ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
                    );
                }
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['success' => true, 'reverted' => $reverted, 'file_id' => $fileId];
    }

    /** Warehouse kind of an ML shipment: Full (fulfillment) or the own warehouse (Flex, agency, collection...). */
    public static function warehouseKind(?string $logisticType): string
    {
        return strtolower(trim((string) $logisticType)) === 'fulfillment' ? 'fulfillment' : 'own';
    }

    /**
     * Stock move of one order item after the load mark: "out" once when sold (open/closed), "restore" once, in
     * the warehouse it left, when the order is cancelled or returned; null otherwise.
     *
     * @param int $out warehouse the item already left (0 = not taken out yet)
     */
    public static function decideMove(string $realStatus, int $inventoryId, int $out, bool $restored): ?string
    {
        $realStatus = strtolower($realStatus);
        if ($out === 0) {
            return $inventoryId > 0 && in_array($realStatus, ['open', 'closed'], true) ? 'out' : null;
        }

        return $realStatus === 'canceled' && !$restored ? 'restore' : null;
    }

    /** ERP → ML stock pushes are allowed only after the company switches the master to "erp". */
    public function canPushToMarketplace(People $company): bool
    {
        return $this->getStockMaster($company) === self::MASTER_ERP;
    }

    public function getStockMaster(People $company): string
    {
        $value = strtolower(trim((string) ($this->configService->getConfig($company, self::CONFIG_STOCK_MASTER) ?? '')));
        $value = trim($value, '"');

        return $value === self::MASTER_ERP ? self::MASTER_ERP : self::MASTER_MARKETPLACE;
    }

    /** @return array{own: int, fulfillment: int}|null */
    public function getMapping(People $company): ?array
    {
        $value = $this->configService->getConfig($company, self::CONFIG_INVENTORIES, true);
        if (!is_array($value) || (int) ($value['own'] ?? 0) <= 0 || (int) ($value['fulfillment'] ?? 0) <= 0) {
            return null;
        }

        return ['own' => (int) $value['own'], 'fulfillment' => (int) $value['fulfillment']];
    }

    public function getLastLoad(People $company): ?array
    {
        $value = $this->configService->getConfig($company, self::CONFIG_LOAD, true);

        return is_array($value) ? $value : null;
    }

    /** @return list<array{product_id:int,product:string,sku:?string,item_id:string,type:string,inventory_id:int,erp_quantity:float,ml_quantity:int,user_products:list<string>,shared_with:list<int>,status:?string}>|array{error:string} */
    private function buildRows(People $company, array $mapping): array
    {
        $connection = $this->connection();
        $linked = $this->linkedListings($company);

        $items = [];
        foreach (array_chunk(array_values(array_unique(array_column($linked, 'item_id'))), self::MULTIGET_SIZE) as $chunk) {
            $response = $this->fetchItems($chunk, $company);
            if ($response === null) {
                return ['error' => 'items_request_failed'];
            }
            foreach ($response as $entry) {
                $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                if ((int) ($entry['code'] ?? 0) === 200 && $body !== null && isset($body['id'])) {
                    $items[(string) $body['id']] = $body;
                }
            }
        }

        $current = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT inventory_id, product_id, available FROM product_inventory WHERE inventory_id IN (:own, :full)',
            ['own' => $mapping['own'], 'full' => $mapping['fulfillment']]
        ) as $row) {
            $current[$row['inventory_id'] . ':' . $row['product_id']] = (float) $row['available'];
        }

        // Stock by location of each user product (read once: listings of the same UP share the stock). The same
        // product can have units in Full and in the own warehouse at the same time.
        $upStock = [];
        foreach ($items as $item) {
            foreach (self::userProductIds($item) as $upId) {
                if (!array_key_exists($upId, $upStock)) {
                    $upStock[$upId] = $this->userProductStock($upId, $company);
                }
            }
        }

        $perProduct = [];
        foreach ($linked as $link) {
            $item = $items[(string) $link['item_id']] ?? null;
            if ($item === null) {
                continue;
            }
            $productId = (int) $link['product_id'];
            $entry = $perProduct[$productId] ?? [
                'product_id' => $productId,
                'product' => (string) $link['product'],
                'sku' => $link['sku'],
                'items' => [],
                'ups' => [],
                'kinds' => [],
                'qty' => ['own' => 0, 'fulfillment' => 0],
                'variations' => 0,
                'status' => $item['status'] ?? null,
            ];
            $entry['items'][] = (string) $link['item_id'];
            $entry['kinds'][self::warehouseKind($item['shipping']['logistic_type'] ?? null)] = true;
            $entry['variations'] += is_array($item['variations'] ?? null) ? count($item['variations']) : 0;

            $ups = self::userProductIds($item);
            $read = $ups !== [] && !in_array(null, array_map(static fn (string $id) => $upStock[$id], $ups), true);
            if ($read) {
                foreach ($ups as $upId) {
                    if (isset($entry['ups'][$upId])) {
                        continue;
                    }
                    $entry['ups'][$upId] = true;
                    $entry['qty']['own'] += $upStock[$upId]['own'];
                    $entry['qty']['fulfillment'] += $upStock[$upId]['fulfillment'];
                }
            } else {
                // No stock by location for this listing: previous reading, by the listing logistic type.
                $kind = self::warehouseKind($item['shipping']['logistic_type'] ?? null);
                $entry['qty'][$kind] += $kind === 'fulfillment'
                    ? $this->fulfillmentQuantity($item, $company)
                    : max(0, (int) ($item['available_quantity'] ?? 0));
            }
            $perProduct[$productId] = $entry;
        }

        // ERP products that point to the same user product (one product per listing in the ERP).
        $productsByUp = [];
        foreach ($perProduct as $entry) {
            foreach (array_keys($entry['ups']) as $upId) {
                $productsByUp[$upId][] = $entry['product_id'];
            }
        }

        $rows = [];
        foreach ($perProduct as $entry) {
            $sharedWith = [];
            foreach (array_keys($entry['ups']) as $upId) {
                $sharedWith = array_merge($sharedWith, array_diff($productsByUp[$upId], [$entry['product_id']]));
            }
            foreach (['own', 'fulfillment'] as $kind) {
                $inventoryId = $mapping[$kind];
                $erp = $current[$inventoryId . ':' . $entry['product_id']] ?? null;
                $ml = $entry['qty'][$kind];
                if ($ml <= 0 && $erp === null && !isset($entry['kinds'][$kind])) {
                    continue;
                }
                $rows[] = [
                    'product_id' => $entry['product_id'],
                    'product' => $entry['product'],
                    'sku' => $entry['sku'],
                    'item_id' => implode(',', $entry['items']),
                    'user_products' => array_keys($entry['ups']),
                    'shared_with' => array_values(array_unique($sharedWith)),
                    'type' => $kind,
                    'inventory_id' => $inventoryId,
                    'erp_quantity' => $erp ?? 0.0,
                    'ml_quantity' => $ml,
                    'variations' => $entry['variations'],
                    'status' => $entry['status'],
                ];
            }
        }

        return $rows;
    }

    /**
     * ML listings linked to the company products, additional ones included (app-community#2343). A merged duplicate
     * still holding its link (api-platform-integration#206) counts for the main product it was merged into.
     *
     * @return list<array{product_id: int|string, product: string, sku: ?string, item_id: string}>
     */
    private function linkedListings(People $company): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT COALESCE(mp.id, p.id) AS product_id, COALESCE(mp.product, p.product) AS product,
                    COALESCE(mp.sku, p.sku) AS sku, de.data_value AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
               LEFT JOIN extra_data mi ON mi.entity_name = 'Product' AND mi.entity_id = p.id
                    AND mi.extra_fields_id IN (SELECT id FROM extra_fields WHERE context = :context AND field_name = :merged)
               LEFT JOIN product mp ON mp.id = mi.data_value
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product' AND p.company_id = :company
              ORDER BY product_id, p.id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId(), 'merged' => MercadoLivreProductMergeService::FIELD_MERGED_INTO]
        );

        return (new MercadoLivreListingStore($this->entityManager))->withAdditional($rows, (int) $company->getId());
    }

    /** Hourly Full reconciliation (api-platform-integration#694), called by the orders sync routine. Null when not due. */
    public function reconcileFulfillmentIfDue(People $company): ?array
    {
        if ($this->getMapping($company) === null) {
            return null;
        }
        $last = $this->configService->getConfig($company, self::CONFIG_FULL_RECONCILE, true);
        if (!MercadoLivreFullStockRules::isDue(is_array($last) ? ($last['ran_at'] ?? null) : null, self::FULL_RECONCILE_INTERVAL_SECONDS, time())) {
            return null;
        }
        $result = $this->reconcileFulfillment($company);
        $this->writeConfig($company, self::CONFIG_FULL_RECONCILE, [
            'ran_at' => date('Y-m-d H:i:s'),
            'success' => (bool) ($result['success'] ?? false),
            'error' => $result['error'] ?? null,
            'changed' => count($result['changes'] ?? []),
            'snapshot_file_id' => $result['snapshot_file_id'] ?? null,
        ]);

        return $result;
    }

    /**
     * The Full warehouse follows the units ML has available in its warehouses (api-platform-integration#694).
     * Units enter and leave Full without any ERP event (inbound, transfer, withdrawal, loss, adjustment), so the
     * sales alone drove the ERP balance below zero. Writes only the products that differ, keeping the ERP balance
     * before in a company file; products sold in Full in the last minutes wait for the next run.
     *
     * @param list<int>|null $productIds only these products (null = every linked product)
     */
    public function reconcileFulfillment(People $company, bool $dryRun = false, ?array $productIds = null): array
    {
        $mapping = $this->getMapping($company);
        if ($mapping === null) {
            return ['success' => false, 'error' => 'missing_mapping'];
        }
        $fullInventoryId = $mapping['fulfillment'];
        $only = $productIds === null ? null : array_flip(array_map('intval', $productIds));

        $itemsByProduct = [];
        foreach ($this->linkedListings($company) as $link) {
            $productId = (int) $link['product_id'];
            if ($only === null || isset($only[$productId])) {
                $itemsByProduct[$productId][] = (string) $link['item_id'];
            }
        }

        $items = [];
        foreach (array_chunk(array_values(array_unique(array_merge([], ...array_values($itemsByProduct)))), self::MULTIGET_SIZE) as $chunk) {
            $response = $this->fetchItems($chunk, $company);
            if ($response === null) {
                return ['success' => false, 'error' => 'items_request_failed'];
            }
            foreach ($response as $entry) {
                $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                if ((int) ($entry['code'] ?? 0) === 200 && $body !== null && isset($body['id'])) {
                    $items[(string) $body['id']] = $body;
                }
            }
        }

        $inventoryIdsByProduct = [];
        $available = [];
        foreach ($itemsByProduct as $productId => $itemIds) {
            foreach ($itemIds as $itemId) {
                foreach (isset($items[$itemId]) ? MercadoLivreFullStockRules::inventoryIds($items[$itemId]) : [] as $inventoryId) {
                    $inventoryIdsByProduct[$productId][] = $inventoryId;
                    $available[$inventoryId] = null;
                }
            }
        }
        foreach (array_keys($available) as $inventoryId) {
            usleep(self::FULL_STOCK_INTERVAL_US);
            $available[$inventoryId] = MercadoLivreFullStockRules::availableOf(
                $this->client->requestApi('GET', '/inventories/' . rawurlencode((string) $inventoryId) . '/stock/fulfillment', [], $company)
            );
        }
        $ml = MercadoLivreFullStockRules::quantities($inventoryIdsByProduct, $available);
        if ($ml === []) {
            return ['success' => true, 'dry_run' => $dryRun, 'read' => 0, 'changes' => []];
        }

        $connection = $this->connection();
        $erp = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT product_id, available FROM product_inventory WHERE inventory_id = :inventory AND product_id IN (:products)',
            ['inventory' => $fullInventoryId, 'products' => array_keys($ml)],
            ['products' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        ) as $row) {
            $erp[(int) $row['product_id']] = (float) $row['available'];
        }
        $recent = array_map('intval', $connection->fetchFirstColumn(
            'SELECT DISTINCT op.product_id FROM order_product op INNER JOIN orders o ON o.id = op.order_id
              WHERE o.provider_id = :company AND o.app = :app AND op.out_inventory_id = :inventory
                AND o.order_date >= :since',
            ['company' => (int) $company->getId(), 'app' => self::CONTEXT, 'inventory' => $fullInventoryId, 'since' => date('Y-m-d H:i:s', time() - self::FULL_RECENT_SALE_SECONDS)]
        ));

        $changes = MercadoLivreFullStockRules::adjustments($erp, $ml, $recent);
        $result = ['success' => true, 'dry_run' => $dryRun, 'read' => count($ml), 'skipped_recent_sale' => count(array_intersect(array_keys($ml), $recent)), 'changes' => $changes];
        if ($dryRun || $changes === []) {
            return $result;
        }

        $snapshot = $this->fileService->addFile(
            $company,
            (string) json_encode(['taken_at' => date('Y-m-d H:i:s'), 'inventory_id' => $fullInventoryId, 'changes' => $changes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'import',
            'ml-full-reconcile-' . date('YmdHis') . '.json',
            'text',
            'json'
        );
        $connection->beginTransaction();
        try {
            foreach ($changes as $change) {
                $connection->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
                     VALUES (:inventory, :product, :quantity, 0, 0, 0, 0, 0)
                     ON DUPLICATE KEY UPDATE available = VALUES(available)',
                    ['inventory' => $fullInventoryId, 'product' => $change['product_id'], 'quantity' => $change['ml']]
                );
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $result + ['snapshot_file_id' => $snapshot->getId()];
    }

    /**
     * User products of each listing (variations first), or null when ML could not be read.
     *
     * @param list<string> $itemIds
     * @return array<string,list<string>>|null
     */
    public function userProductsByItem(array $itemIds, People $company): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $itemIds))), self::MULTIGET_SIZE) as $chunk) {
            $response = $this->fetchItems($chunk, $company);
            if ($response === null) {
                return null;
            }
            foreach ($response as $entry) {
                $body = is_array($entry['body'] ?? null) ? $entry['body'] : null;
                if ((int) ($entry['code'] ?? 0) === 200 && $body !== null && isset($body['id'])) {
                    $out[(string) $body['id']] = self::userProductIds($body);
                }
            }
        }

        return $out;
    }

    /**
     * Multiget of up to 20 listings. ML answers it with an intermittent 403 under load, so it is retried and,
     * if it keeps failing, the listings are read one by one.
     */
    private function fetchItems(array $ids, People $company): ?array
    {
        $path = '/items?ids=' . implode(',', array_map('rawurlencode', $ids))
            . '&attributes=id,status,available_quantity,inventory_id,user_product_id,shipping,variations';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $response = $this->client->requestApi('GET', $path, [], $company);
            if (is_array($response) && array_is_list($response)) {
                return $response;
            }
            usleep(500000 * ($attempt + 1));
        }

        $entries = [];
        foreach ($ids as $id) {
            $item = $this->client->getItem((string) $id, $company);
            if (!is_array($item)) {
                return null;
            }
            $entries[] = ['code' => 200, 'body' => $item];
        }

        return $entries;
    }

    /** @return list<string> user products of a listing (of each variation when it has variations). */
    public static function userProductIds(array $item): array
    {
        $ids = [];
        foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
            if (!empty($variation['user_product_id'])) {
                $ids[] = (string) $variation['user_product_id'];
            }
        }
        if ($ids === [] && !empty($item['user_product_id'])) {
            $ids[] = (string) $item['user_product_id'];
        }

        return array_values(array_unique($ids));
    }

    /**
     * Units of one stock response by warehouse kind: meli_facility is Full; selling_address and seller_warehouse
     * are the seller's own warehouse (Flex, agency, collection).
     *
     * @return array{own: int, fulfillment: int}|null
     */
    public static function locationQuantities(mixed $stock): ?array
    {
        if (!is_array($stock) || !is_array($stock['locations'] ?? null)) {
            return null;
        }
        $quantities = ['own' => 0, 'fulfillment' => 0];
        foreach ($stock['locations'] as $location) {
            $type = strtolower((string) ($location['type'] ?? ''));
            $quantity = max(0, (int) ($location['quantity'] ?? 0));
            if ($type === 'meli_facility') {
                $quantities['fulfillment'] += $quantity;
            } elseif (in_array($type, ['selling_address', 'seller_warehouse'], true)) {
                $quantities['own'] += $quantity;
            }
        }

        return $quantities;
    }

    /** GET /user-products/{id}/stock (100 requests per minute), retried on failure; null when it can't be read. */
    private function userProductStock(string $userProductId, People $company): ?array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            usleep(self::USER_PRODUCT_STOCK_INTERVAL_US * ($attempt + 1));
            $quantities = self::locationQuantities(
                $this->client->requestApi('GET', '/user-products/' . rawurlencode($userProductId) . '/stock', [], $company)
            );
            if ($quantities !== null) {
                return $quantities;
            }
        }

        return null;
    }

    /** Available units in the ML warehouses: /inventories/{id}/stock/fulfillment of the listing (or of each variation). */
    private function fulfillmentQuantity(array $item, People $company): int
    {
        $inventoryIds = [];
        foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
            if (!empty($variation['inventory_id'])) {
                $inventoryIds[] = (string) $variation['inventory_id'];
            }
        }
        if ($inventoryIds === [] && !empty($item['inventory_id'])) {
            $inventoryIds[] = (string) $item['inventory_id'];
        }
        if ($inventoryIds === []) {
            return max(0, (int) ($item['available_quantity'] ?? 0));
        }

        $total = 0;
        foreach (array_unique($inventoryIds) as $inventoryId) {
            $stock = $this->client->requestApi('GET', '/inventories/' . rawurlencode($inventoryId) . '/stock/fulfillment', [], $company);
            if (!is_array($stock) || !isset($stock['available_quantity'])) {
                return max(0, (int) ($item['available_quantity'] ?? 0));
            }
            $total += max(0, (int) $stock['available_quantity']);
        }

        return $total;
    }

    private function summarize(array $rows): array
    {
        $changed = array_values(array_filter($rows, static fn (array $r): bool => (float) $r['erp_quantity'] !== (float) $r['ml_quantity']));
        $units = ['own' => 0, 'fulfillment' => 0];
        $products = ['own' => 0, 'fulfillment' => 0];
        $changedBy = ['own' => 0, 'fulfillment' => 0];
        $withStock = [];
        $mlUnits = ['own' => 0, 'fulfillment' => 0];
        $seenUps = [];
        foreach ($rows as $row) {
            $kind = $row['type'];
            $units[$kind] += $row['ml_quantity'];
            if ($row['ml_quantity'] > 0) {
                $products[$kind]++;
                $withStock[$row['product_id']][$kind] = true;
            }
            if ((float) $row['erp_quantity'] !== (float) $row['ml_quantity']) {
                $changedBy[$kind]++;
            }
            // Units in ML counted once per user product (several ERP products can point to the same one).
            $ups = $row['user_products'] ?? [];
            $key = $ups === [] ? 'p' . $row['product_id'] : implode(',', $ups);
            if (!isset($seenUps[$kind][$key])) {
                $seenUps[$kind][$key] = true;
                $mlUnits[$kind] += $row['ml_quantity'];
            }
        }
        $shared = array_unique(array_column(array_filter($rows, static fn (array $r): bool => ($r['shared_with'] ?? []) !== []), 'product_id'));

        return [
            'products' => $products,
            'units' => $units,
            'changed' => count($changed),
            'changed_by_type' => $changedBy,
            'both_locations' => count(array_filter($withStock, static fn (array $kinds): bool => count($kinds) === 2)),
            'ml_units' => $mlUnits,
            'shared_user_product_products' => count($shared),
            'with_variations' => count(array_unique(array_column(array_filter($rows, static fn (array $r): bool => $r['variations'] > 0), 'product_id'))),
            'changes' => array_map(static fn (array $r): array => [
                'product_id' => $r['product_id'],
                'product' => $r['product'],
                'sku' => $r['sku'],
                'item_id' => $r['item_id'],
                'type' => $r['type'],
                'erp_quantity' => $r['erp_quantity'],
                'ml_quantity' => $r['ml_quantity'],
            ], $changed),
        ];
    }

    /** Listings of the seller in ML (all statuses) that have no product linked in the ERP. */
    private function countUnlinkedListings(People $company, int $linked): ?int
    {
        $sellerId = trim((string) ($this->configService->getConfig($company, 'mercado-livre-user-id') ?? ''), "\" \n");
        if ($sellerId === '') {
            return null;
        }
        $response = $this->client->requestApi('GET', '/users/' . rawurlencode($sellerId) . '/items/search?limit=1', [], $company);
        if (!is_array($response) || !isset($response['paging']['total'])) {
            return null;
        }

        return max(0, (int) $response['paging']['total'] - $linked);
    }

    private function moveStock(int $inventoryId, int $productId, float $delta, bool $floorZero = false): void
    {
        if ($floorZero) {
            $this->connection()->executeStatement(
                'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
                 VALUES (:inventory, :product, :initial, 0, 0, 0, 0, 0)
                 ON DUPLICATE KEY UPDATE available = GREATEST(0, available + :delta)',
                ['inventory' => $inventoryId, 'product' => $productId, 'initial' => max(0.0, $delta), 'delta' => $delta]
            );
            return;
        }
        $this->connection()->executeStatement(
            'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
             VALUES (:inventory, :product, :delta, 0, 0, 0, 0, 0)
             ON DUPLICATE KEY UPDATE available = available + VALUES(available)',
            ['inventory' => $inventoryId, 'product' => $productId, 'delta' => $delta]
        );
    }

    private function extraValue(int $orderProductId, string $field): ?string
    {
        return $this->extraDataService->getExtraDataValue(self::CONTEXT, 'OrderProduct', $orderProductId, $field);
    }

    private function listInventories(People $company): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['inventory'],
            'type' => (string) $r['type'],
        ], $this->connection()->fetchAllAssociative(
            'SELECT id, inventory, type FROM inventory WHERE people_id = ? ORDER BY id',
            [(int) $company->getId()]
        ));
    }

    private function companyInventoryId(People $company, mixed $id): ?int
    {
        $id = (int) $id;
        if ($id <= 0) {
            return null;
        }
        $found = $this->connection()->fetchOne('SELECT id FROM inventory WHERE id = ? AND people_id = ?', [$id, (int) $company->getId()]);

        return $found !== false ? (int) $found : null;
    }

    private function createInventory(People $company, string $name, string $type): int
    {
        $existing = $this->connection()->fetchOne(
            'SELECT id FROM inventory WHERE people_id = ? AND type = ? AND inventory = ? ORDER BY id LIMIT 1',
            [(int) $company->getId(), $type, $name]
        );
        if ($existing !== false) {
            return (int) $existing;
        }

        $this->connection()->executeStatement(
            'INSERT INTO inventory (inventory, type, people_id) VALUES (?, ?, ?)',
            [$name, $type, (int) $company->getId()]
        );

        return (int) $this->connection()->lastInsertId();
    }

    private function writeConfig(People $company, string $key, array $value): void
    {
        $config = $this->configService->discoveryConfig($company, $key);
        if ($config === null) {
            return;
        }
        if (!$config->getModule() instanceof Module) {
            $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
        }
        $config->setConfigValue((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $config->setVisibility('private');
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }

    private function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
