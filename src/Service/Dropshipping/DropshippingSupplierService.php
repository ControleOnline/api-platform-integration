<?php

namespace ControleOnline\Service\Dropshipping;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Library\Dropshipping\DropshippingRouting;
use ControleOnline\Library\Dropshipping\GenericRestSupplierConnector;
use ControleOnline\Library\Dropshipping\SupplierConfig;
use ControleOnline\Library\Dropshipping\SupplierConnector;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Service\ConfigService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Dropshipping suppliers as a separate stock (api-platform-integration#533).
 *
 * Each supplier has ONE warehouse (inventory type "dropshipping", inventory.supplier_id = supplier people) per
 * company. Its balance is the supplier quantity, written only by syncStock(); sales never move it and never touch
 * own or Full stock. The connection lives in the company config "dropshipping-supplier-<key>" (JSON: key, base_url,
 * token, auth_header, auth_scheme, mapping, supplier_id, inventory_id, enabled); the token comes from the TeamPass
 * entry of the supplier and is never logged.
 */
class DropshippingSupplierService
{
    public const CONFIG_PREFIX = 'dropshipping-supplier-';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly GuzzleSupplierTransport $transport,
    ) {
    }

    /** @return ?array<string, mixed> */
    public function getConfigData(People $company, string $key): ?array
    {
        $value = $this->configService->getConfig($company, self::CONFIG_PREFIX . strtolower(trim($key)), true);

        return is_array($value) ? $value : null;
    }

    public function connector(People $company, string $key, ?SupplierTransport $transport = null): SupplierConnector
    {
        $data = $this->getConfigData($company, $key);
        if ($data === null || empty($data['enabled'])) {
            throw new SupplierException(sprintf('Fornecedor %s não configurado para a empresa.', $key));
        }
        $config = SupplierConfig::fromArray($data + ['key' => $key]);
        if (!$config->isUsable()) {
            throw new SupplierException(sprintf('Fornecedor %s sem URL https ou sem token (cadastrar a credencial da conta).', $key));
        }

        return new GenericRestSupplierConnector($config, $transport ?? $this->transport);
    }

    /** Creates (or finds) the supplier warehouse of the company. Never reuses an own or Full warehouse. */
    public function ensureInventory(People $company, People $supplier, string $name): int
    {
        $found = $this->connection()->fetchOne(
            'SELECT id FROM inventory WHERE people_id = ? AND type = ? AND supplier_id = ? ORDER BY id LIMIT 1',
            [(int) $company->getId(), DropshippingRouting::TYPE, (int) $supplier->getId()]
        );
        if ($found !== false) {
            return (int) $found;
        }
        $this->connection()->executeStatement(
            'INSERT INTO inventory (inventory, type, people_id, supplier_id) VALUES (?, ?, ?, ?)',
            [$name, DropshippingRouting::TYPE, (int) $company->getId(), (int) $supplier->getId()]
        );

        return (int) $this->connection()->lastInsertId();
    }

    /**
     * Pulls the supplier stock into the supplier warehouse (dry-run by default in the command).
     *
     * @return array{success: bool, dry_run: bool, inventory_id: int, rows: int, changed: int, changes: list<array<string, mixed>>}
     */
    public function syncStock(People $company, string $key, bool $dryRun = true, ?SupplierConnector $connector = null): array
    {
        $data = $this->getConfigData($company, $key) ?? [];
        $supplierId = (int) ($data['supplier_id'] ?? 0);
        $inventoryId = (int) ($data['inventory_id'] ?? 0);
        if ($supplierId <= 0 || $inventoryId <= 0) {
            throw new SupplierException('Configuração sem supplier_id/inventory_id.');
        }
        $inventory = $this->connection()->fetchAssociative(
            'SELECT id, type, supplier_id FROM inventory WHERE id = ? AND people_id = ?',
            [$inventoryId, (int) $company->getId()]
        );
        // The only warehouse a supplier sync may write: a dropshipping one, owned by this supplier.
        if (!$inventory || !DropshippingRouting::isDropshippingInventory($inventory['type']) || (int) $inventory['supplier_id'] !== $supplierId) {
            throw new SupplierException('O local de estoque não é o depósito dropshipping deste fornecedor; nada foi gravado.');
        }

        $productBySku = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT pp.supplier_sku, pp.product_id FROM product_people pp INNER JOIN product p ON p.id = pp.product_id
             WHERE pp.people_id = ? AND p.company_id = ? AND pp.supplier_sku IS NOT NULL AND pp.supplier_sku <> ''",
            [$supplierId, (int) $company->getId()]
        ) as $row) {
            $productBySku[(string) $row['supplier_sku']] = (int) $row['product_id'];
        }

        $connector ??= $this->connector($company, $key);
        $plan = DropshippingRouting::plan($connector->fetchStock($productBySku === [] ? [] : array_keys($productBySku)), $productBySku);

        $current = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT product_id, available FROM product_inventory WHERE inventory_id = ?', [$inventoryId]) as $row) {
            $current[(int) $row['product_id']] = (float) $row['available'];
        }
        $changes = [];
        foreach ($plan as $item) {
            $before = $current[$item['product_id']] ?? null;
            if ($before !== null && abs($before - $item['available']) < 0.0005 && $item['cost'] === null && $item['lead_time_days'] === null) {
                continue;
            }
            $changes[] = $item + ['before' => $before];
        }

        if (!$dryRun) {
            foreach ($changes as $change) {
                $this->connection()->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
                     VALUES (:inventory, :product, :quantity, 0, 0, 0, 0, 0)
                     ON DUPLICATE KEY UPDATE available = VALUES(available)',
                    ['inventory' => $inventoryId, 'product' => $change['product_id'], 'quantity' => $change['available']]
                );
                if ($change['cost'] !== null || $change['lead_time_days'] !== null) {
                    $this->connection()->executeStatement(
                        'UPDATE product_people SET cost_price = COALESCE(:cost, cost_price), lead_time_days = COALESCE(:lead, lead_time_days)
                         WHERE people_id = :supplier AND product_id = :product',
                        ['cost' => $change['cost'], 'lead' => $change['lead_time_days'], 'supplier' => $supplierId, 'product' => $change['product_id']]
                    );
                }
            }
        }

        return ['success' => true, 'dry_run' => $dryRun, 'inventory_id' => $inventoryId, 'rows' => count($plan), 'changed' => count($changes), 'changes' => $changes];
    }

    /**
     * Supplier responsible for a product when it is sold on a marketplace, or null when it ships from own/Full stock.
     *
     * @return ?array{inventory_id: int, supplier_id: int}
     */
    public function sourceForProduct(int $productId, People $company): ?array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT i.id AS inventory_id, i.type, i.supplier_id FROM product_inventory pi INNER JOIN inventory i ON i.id = pi.inventory_id
             WHERE pi.product_id = ? AND i.people_id = ?',
            [$productId, (int) $company->getId()]
        );

        return $rows === [] ? null : DropshippingRouting::source($rows);
    }

    /**
     * Marks the order and its items with the supplier (sale of a dropshipping product): out_inventory = supplier
     * warehouse, "dropshipping" in the order data. Returns the order_product ids handled here, which the stock move
     * must skip (no own/Full stock is taken out).
     *
     * @return array<int, true>
     */
    public function markOrder(Order $order): array
    {
        $company = $order->getProvider();
        if (!$company instanceof People) {
            return [];
        }
        $handled = [];
        $suppliers = [];
        foreach ($order->getOrderProducts() as $orderProduct) {
            $product = $orderProduct->getProduct();
            if ($product === null || !$orderProduct->getId()) {
                continue;
            }
            $source = $this->sourceForProduct((int) $product->getId(), $company);
            if ($source === null) {
                continue;
            }
            $handled[(int) $orderProduct->getId()] = true;
            $suppliers[$source['supplier_id']] = $source['inventory_id'];
            if ((int) ($orderProduct->getOutInventory()?->getId() ?? 0) !== $source['inventory_id']) {
                $inventory = $this->entityManager->find(\ControleOnline\Entity\Inventory::class, $source['inventory_id']);
                if ($inventory instanceof \ControleOnline\Entity\Inventory) {
                    $orderProduct->setOutInventory($inventory);
                }
            }
        }
        if ($suppliers !== []) {
            $order->addOtherInformations(DropshippingRouting::ORDER_KEY, [
                'suppliers' => array_map(static fn (int $supplier, int $inventory): array => ['supplier_id' => $supplier, 'inventory_id' => $inventory], array_keys($suppliers), array_values($suppliers)),
                'flex' => false,
            ]);
        }

        return $handled;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
