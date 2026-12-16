<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\File;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\FileService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Several Mercado Livre listings for one ERP product (api-platform-integration#206).
 *
 * The ERP used to get one product per listing, so listings of the same ML user product (same physical stock)
 * became separate products with mirrored stock and split sales. Merging keeps one main product per user product
 * (the one with more orders; on a tie, the oldest) and, for each duplicate:
 * - moves its order items, stock rows (adding reservations, purchases and transit) and suppliers to the main one;
 * - keeps the duplicate and the link of its listing, inactive, with "merged_into" pointing to the main product, so
 *   new orders of that listing go to the main product and the stock preview/load add the listings up there;
 * - records every row it touched in a backup file of the company, so revert() undoes exactly that.
 */
class MercadoLivreProductMergeService
{
    public const FIELD_MERGED_INTO = 'merged_into';
    public const CONFIG_MERGE = 'mercado-livre-product-merge';

    private const CONTEXT = 'MercadoLivre';
    private const INVENTORY_SUMS = ['sales', 'purchases', 'transit'];

    /** @var array<int,int> */
    private array $canonical = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreStockService $stockService,
        private readonly ConfigService $configService,
        private readonly FileService $fileService,
        private readonly ExtraDataService $extraDataService,
        private readonly MercadoLivreClient $client,
    ) {}

    /** GTIN-like SKU of a listing (SELLER_SKU attribute or seller_custom_field, 8 to 14 digits), or ''. */
    public static function gtinSku(array $item): string
    {
        $values = [];
        foreach ((array) ($item['attributes'] ?? []) as $attribute) {
            if (is_array($attribute) && ($attribute['id'] ?? '') === 'SELLER_SKU') {
                $values[] = (string) ($attribute['value_name'] ?? '');
            }
        }
        $values[] = (string) ($item['seller_custom_field'] ?? '');
        foreach ($values as $value) {
            $value = trim($value);
            if (preg_match('/^\d{8,14}$/', $value)) {
                return ltrim($value, '0');
            }
        }

        return '';
    }

    /** Main product of a merged duplicate (or the product itself). */
    public function canonicalProductId(int $productId): int
    {
        if ($productId <= 0) {
            return $productId;
        }
        if (!array_key_exists($productId, $this->canonical)) {
            $target = $this->connection()->fetchOne(
                "SELECT de.data_value FROM extra_data de
                   JOIN extra_fields ef ON ef.id = de.extra_fields_id
                  WHERE ef.context = :context AND ef.field_name = :field AND de.entity_name = 'Product' AND de.entity_id = :id
                  ORDER BY de.id DESC LIMIT 1",
                ['context' => self::CONTEXT, 'field' => self::FIELD_MERGED_INTO, 'id' => (string) $productId]
            );
            $this->canonical[$productId] = is_numeric($target) && (int) $target > 0 ? (int) $target : $productId;
        }

        return $this->canonical[$productId];
    }

    public function isMerged(int $productId): bool
    {
        return $this->canonicalProductId($productId) !== $productId;
    }

    /**
     * Groups of ERP products of the company whose listings share a user product, with the main product chosen
     * and what would move. Nothing is written.
     *
     * @return array{success:bool,error?:string,groups?:list<array>,totals?:array,warnings?:list<string>}
     */
    public function plan(People $company, ?array $onlyProducts = null, bool $bySku = false): array
    {
        $connection = $this->connection();
        $links = $connection->fetchAllAssociative(
            "SELECT p.id AS product_id, p.product, p.active, de.data_value AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product' AND p.company_id = :company
              ORDER BY p.id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId()]
        );
        $links = array_values(array_filter($links, fn (array $l): bool => !$this->isMerged((int) $l['product_id'])));
        if ($links === []) {
            return ['success' => true, 'groups' => [], 'totals' => $this->totals([]), 'warnings' => []];
        }

        $upsByItem = $this->stockService->userProductsByItem(array_column($links, 'item_id'), $company);
        if ($upsByItem === null) {
            return ['success' => false, 'error' => 'items_request_failed'];
        }

        // Union of products that share any user product.
        $parent = [];
        $find = function (int $x) use (&$parent, &$find): int {
            return ($parent[$x] ?? $x) === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $productsByUp = [];
        $products = [];
        $warnings = [];
        foreach ($links as $link) {
            $productId = (int) $link['product_id'];
            $products[$productId] = ['id' => $productId, 'name' => (string) $link['product'], 'active' => (bool) $link['active']];
            $parent[$productId] ??= $productId;
            $ups = $upsByItem[(string) $link['item_id']] ?? null;
            if ($ups === null) {
                $warnings[] = sprintf('Anúncio %s do produto %d não foi lido no Mercado Livre.', $link['item_id'], $productId);
                continue;
            }
            foreach ($ups as $up) {
                $productsByUp[$up][] = $productId;
            }
        }
        if ($bySku) {
            // Same GTIN-like SKU = same product (api-platform-integration: merge by SKU).
            foreach ($links as $link) {
                $item = $this->client->requestApi('GET', '/items/' . rawurlencode((string) $link['item_id']), ['query' => ['attributes' => 'id,seller_custom_field,attributes', 'include_attributes' => 'all']], $company);
                $sku = is_array($item) ? self::gtinSku($item) : '';
                if ($sku !== '') {
                    $productsByUp['sku:' . $sku][] = (int) $link['product_id'];
                }
            }
        }
        foreach ($productsByUp as $ids) {
            $first = $find($ids[0]);
            foreach ($ids as $id) {
                $root = $find($id);
                if ($root !== $first) {
                    $parent[$root] = $first;
                }
            }
        }
        $members = [];
        foreach (array_keys($products) as $id) {
            $members[$find($id)][] = $id;
        }
        $members = array_values(array_filter($members, static fn (array $ids): bool => count($ids) > 1));
        if ($onlyProducts !== null) {
            $only = array_map('intval', $onlyProducts);
            $members = array_values(array_filter($members, static fn (array $ids): bool => array_intersect($ids, $only) !== []));
        }
        if ($members === []) {
            return ['success' => true, 'groups' => [], 'totals' => $this->totals([]), 'warnings' => $warnings];
        }

        $ids = array_merge(...$members);
        $orders = $this->countBy('SELECT product_id AS id, COUNT(DISTINCT order_id) AS n FROM order_product WHERE product_id IN (?) GROUP BY product_id', $ids);
        $items = $this->countBy('SELECT product_id AS id, COUNT(*) AS n FROM order_product WHERE product_id IN (?) GROUP BY product_id', $ids);
        $parents = $this->countBy('SELECT parent_product_id AS id, COUNT(*) AS n FROM order_product WHERE parent_product_id IN (?) GROUP BY parent_product_id', $ids);
        $stock = $this->countBy('SELECT product_id AS id, COUNT(*) AS n FROM product_inventory WHERE product_id IN (?) GROUP BY product_id', $ids);
        $people = $this->countBy('SELECT product_id AS id, COUNT(*) AS n FROM product_people WHERE product_id IN (?) GROUP BY product_id', $ids);
        $openOrders = $this->countBy("SELECT op.product_id AS id, COUNT(DISTINCT op.order_id) AS n FROM order_product op JOIN orders o ON o.id = op.order_id JOIN status s ON s.id = o.status_id
                                       WHERE op.product_id IN (?) AND s.real_status IN ('open', 'pending') GROUP BY op.product_id", $ids);
        $inventories = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->connection()->fetchAllAssociative('SELECT product_id, inventory_id, available FROM product_inventory WHERE product_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]) as $row) {
                if ((int) $row['available'] !== 0) {
                    $inventories[(int) $row['product_id']][(int) $row['inventory_id']] = (int) $row['available'];
                }
            }
        }
        $composition = $this->countBy('SELECT product_id AS id, COUNT(*) AS n FROM product_group_product WHERE product_id IN (?) GROUP BY product_id', $ids);
        foreach ($this->countBy('SELECT product_child_id AS id, COUNT(*) AS n FROM product_group_product WHERE product_child_id IN (?) GROUP BY product_child_id', $ids) as $id => $n) {
            $composition[$id] = ($composition[$id] ?? 0) + $n;
        }
        $itemsByProduct = [];
        foreach ($links as $link) {
            $itemsByProduct[(int) $link['product_id']][] = (string) $link['item_id'];
        }

        $groups = [];
        foreach ($members as $group) {
            // Main product: more orders; on a tie, the oldest (lowest id).
            usort($group, static fn (int $a, int $b): int => (($orders[$b] ?? 0) <=> ($orders[$a] ?? 0)) ?: ($a <=> $b));
            $main = array_shift($group);
            $ups = [];
            foreach (array_merge([$main], $group) as $id) {
                foreach ($itemsByProduct[$id] ?? [] as $item) {
                    $ups = array_merge($ups, $upsByItem[$item] ?? []);
                }
            }
            $duplicates = [];
            foreach ($group as $id) {
                if (($composition[$id] ?? 0) > 0) {
                    $warnings[] = sprintf('Produto %d faz parte de composição (product_group_product): fica fora da unificação.', $id);
                    continue;
                }
                $duplicates[] = [
                    'product_id' => $id,
                    'product' => $products[$id]['name'],
                    'active' => $products[$id]['active'],
                    'items' => $itemsByProduct[$id] ?? [],
                    'orders' => $orders[$id] ?? 0,
                    'order_items' => $items[$id] ?? 0,
                    'parent_order_items' => $parents[$id] ?? 0,
                    'stock_rows' => $stock[$id] ?? 0,
                    'suppliers' => $people[$id] ?? 0,
                    'open_orders' => $openOrders[$id] ?? 0,
                    // Conflict: stock with units on both products in the same warehouse, or open orders on the duplicate.
                    'conflict' => ($openOrders[$id] ?? 0) > 0 || array_intersect_key($inventories[$id] ?? [], $inventories[$main] ?? []) !== [],
                ];
            }
            if ($duplicates === []) {
                continue;
            }
            $groups[] = [
                'main' => [
                    'product_id' => $main,
                    'product' => $products[$main]['name'],
                    'items' => $itemsByProduct[$main] ?? [],
                    'orders' => $orders[$main] ?? 0,
                ],
                'user_products' => array_values(array_unique($ups)),
                'duplicates' => $duplicates,
            ];
        }

        return ['success' => true, 'groups' => $groups, 'totals' => $this->totals($groups), 'warnings' => $warnings];
    }

    /**
     * Runs the plan in one transaction and keeps a backup of every touched row.
     *
     * @return array{success:bool,error?:string,merged?:int,groups?:int,backup_file_id?:int,totals?:array}
     */
    public function merge(People $company, array $plan): array
    {
        if (empty($plan['success'])) {
            return ['success' => false, 'error' => $plan['error'] ?? 'invalid_plan'];
        }
        if (($plan['groups'] ?? []) === []) {
            return ['success' => true, 'merged' => 0, 'groups' => 0, 'totals' => $this->totals([])];
        }

        $connection = $this->connection();
        $fieldId = $this->mergedIntoFieldId();
        $backup = ['company_id' => (int) $company->getId(), 'merged_at' => date('Y-m-d H:i:s'), 'groups' => []];
        $merged = 0;

        $connection->beginTransaction();
        try {
            foreach ($plan['groups'] as $group) {
                $main = (int) $group['main']['product_id'];
                $groupBackup = ['main' => $main, 'duplicates' => []];
                foreach ($group['duplicates'] as $duplicate) {
                    $id = (int) $duplicate['product_id'];
                    if ($this->isMerged($id) || $id === $main) {
                        continue;
                    }
                    $groupBackup['duplicates'][] = $this->mergeOne($connection, $fieldId, $id, $main);
                    $this->canonical[$id] = $main;
                    $merged++;
                }
                if ($groupBackup['duplicates'] !== []) {
                    $backup['groups'][] = $groupBackup;
                }
            }

            $file = $this->fileService->addFile(
                $company,
                (string) json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'import',
                'ml-product-merge-' . date('YmdHis') . '.json',
                'text',
                'json'
            );
            $history = $this->history($company);
            $history[] = [
                'merged_at' => $backup['merged_at'],
                'file_id' => $file->getId(),
                'groups' => count($backup['groups']),
                'merged' => $merged,
                'reverted_at' => null,
            ];
            $this->writeConfig($company, ['runs' => $history]);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            $this->canonical = [];
            throw $exception;
        }

        return ['success' => true, 'merged' => $merged, 'groups' => count($backup['groups']), 'backup_file_id' => $file->getId(), 'totals' => $plan['totals'] ?? null];
    }

    /**
     * Undoes the last merge that was not reverted yet (or the one of $fileId), from its backup.
     *
     * @return array{success:bool,error?:string,reverted?:int,file_id?:int}
     */
    public function revert(People $company, ?int $fileId = null): array
    {
        $history = $this->history($company);
        $index = null;
        foreach ($history as $i => $run) {
            if (($run['reverted_at'] ?? null) === null && ($fileId === null || (int) $run['file_id'] === $fileId)) {
                $index = $i;
            }
        }
        if ($index === null) {
            return ['success' => false, 'error' => 'nothing_to_revert'];
        }
        $file = $this->entityManager->find(File::class, (int) $history[$index]['file_id']);
        $backup = $file instanceof File ? json_decode($file->getContent(true), true) : null;
        if (!is_array($backup) || !is_array($backup['groups'] ?? null)) {
            return ['success' => false, 'error' => 'backup_not_found'];
        }

        $connection = $this->connection();
        $fieldId = $this->mergedIntoFieldId();
        $reverted = 0;
        $connection->beginTransaction();
        try {
            foreach (array_reverse($backup['groups']) as $group) {
                foreach (array_reverse($group['duplicates']) as $duplicate) {
                    $this->revertOne($connection, $fieldId, (int) $group['main'], $duplicate);
                    unset($this->canonical[(int) $duplicate['product_id']]);
                    $reverted++;
                }
            }
            $history[$index]['reverted_at'] = date('Y-m-d H:i:s');
            $this->writeConfig($company, ['runs' => $history]);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['success' => true, 'reverted' => $reverted, 'file_id' => (int) $history[$index]['file_id']];
    }

    /** @return list<array{merged_at:string,file_id:int,groups:int,merged:int,reverted_at:?string}> */
    public function history(People $company): array
    {
        $value = $this->configService->getConfig($company, self::CONFIG_MERGE, true);

        return is_array($value) && is_array($value['runs'] ?? null) ? array_values($value['runs']) : [];
    }

    private function mergeOne(Connection $connection, int $fieldId, int $id, int $main): array
    {
        $record = ['product_id' => $id, 'active' => (int) $connection->fetchOne('SELECT active FROM product WHERE id = ?', [$id])];

        $record['order_items'] = array_map('intval', $connection->fetchFirstColumn('SELECT id FROM order_product WHERE product_id = ?', [$id]));
        if ($record['order_items'] !== []) {
            $connection->executeStatement('UPDATE order_product SET product_id = ? WHERE product_id = ?', [$main, $id]);
        }
        $record['parent_order_items'] = array_map('intval', $connection->fetchFirstColumn('SELECT id FROM order_product WHERE parent_product_id = ?', [$id]));
        if ($record['parent_order_items'] !== []) {
            $connection->executeStatement('UPDATE order_product SET parent_product_id = ? WHERE parent_product_id = ?', [$main, $id]);
        }

        // Stock rows: moved when the main product has none in that warehouse; otherwise reservations, purchases and
        // transit are added to the main row, the available stock keeps the larger value (listings of the same user
        // product mirror it) and the duplicate row is removed (both rows are in the backup).
        $record['stock_moved'] = [];
        $record['stock_merged'] = [];
        foreach ($connection->fetchAllAssociative('SELECT * FROM product_inventory WHERE product_id = ?', [$id]) as $row) {
            $target = $connection->fetchAssociative(
                'SELECT * FROM product_inventory WHERE product_id = ? AND inventory_id = ?',
                [$main, $row['inventory_id']]
            );
            if ($target === false) {
                $connection->executeStatement('UPDATE product_inventory SET product_id = ? WHERE id = ?', [$main, $row['id']]);
                $record['stock_moved'][] = (int) $row['id'];
                continue;
            }
            $set = ['available = GREATEST(available, :available)'];
            $params = ['available' => (int) $row['available'], 'id' => (int) $target['id']];
            foreach (self::INVENTORY_SUMS as $column) {
                $set[] = sprintf('%1$s = %1$s + :%1$s', $column);
                $params[$column] = (int) $row[$column];
            }
            $connection->executeStatement(sprintf('UPDATE product_inventory SET %s WHERE id = :id', implode(', ', $set)), $params);
            $connection->executeStatement('DELETE FROM product_inventory WHERE id = ?', [$row['id']]);
            $record['stock_merged'][] = ['duplicate_row' => $row, 'main_row_before' => $target];
        }

        // Suppliers the main product does not have yet.
        $record['suppliers_moved'] = [];
        foreach ($connection->fetchAllAssociative('SELECT id, people_id, role FROM product_people WHERE product_id = ?', [$id]) as $row) {
            $exists = $connection->fetchOne(
                'SELECT id FROM product_people WHERE product_id = ? AND people_id = ? AND role = ?',
                [$main, $row['people_id'], $row['role']]
            );
            if ($exists === false) {
                $connection->executeStatement('UPDATE product_people SET product_id = ? WHERE id = ?', [$main, $row['id']]);
                $record['suppliers_moved'][] = (int) $row['id'];
            }
        }

        $connection->executeStatement(
            "INSERT INTO extra_data (extra_fields_id, entity_id, entity_name, data_value, source) VALUES (?, ?, 'Product', ?, 'mercadolivre')",
            [$fieldId, (string) $id, (string) $main]
        );
        $connection->executeStatement('UPDATE product SET active = 0 WHERE id = ?', [$id]);

        return $record;
    }

    private function revertOne(Connection $connection, int $fieldId, int $main, array $record): void
    {
        $id = (int) $record['product_id'];
        foreach (array_chunk($record['order_items'] ?? [], 500) as $chunk) {
            $connection->executeStatement('UPDATE order_product SET product_id = ? WHERE id IN (?)', [$id, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
        }
        foreach (array_chunk($record['parent_order_items'] ?? [], 500) as $chunk) {
            $connection->executeStatement('UPDATE order_product SET parent_product_id = ? WHERE id IN (?)', [$id, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
        }
        foreach ($record['stock_moved'] ?? [] as $rowId) {
            $connection->executeStatement('UPDATE product_inventory SET product_id = ? WHERE id = ?', [$id, $rowId]);
        }
        foreach ($record['stock_merged'] ?? [] as $merged) {
            $before = $merged['main_row_before'];
            $set = [];
            $params = ['id' => (int) $before['id']];
            foreach (array_merge(['available'], self::INVENTORY_SUMS) as $column) {
                $set[] = sprintf('%1$s = :%1$s', $column);
                $params[$column] = (int) $before[$column];
            }
            $connection->executeStatement(sprintf('UPDATE product_inventory SET %s WHERE id = :id', implode(', ', $set)), $params);
            $connection->insert('product_inventory', $merged['duplicate_row']);
        }
        foreach ($record['suppliers_moved'] ?? [] as $rowId) {
            $connection->executeStatement('UPDATE product_people SET product_id = ? WHERE id = ?', [$id, $rowId]);
        }
        $connection->executeStatement(
            "DELETE FROM extra_data WHERE extra_fields_id = ? AND entity_name = 'Product' AND entity_id = ?",
            [$fieldId, (string) $id]
        );
        $connection->executeStatement('UPDATE product SET active = ? WHERE id = ?', [(int) ($record['active'] ?? 1), $id]);
    }

    /** @return array<int,int> */
    private function countBy(string $sql, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $rows = $this->connection()->fetchAllAssociative($sql, [$chunk], [ArrayParameterType::INTEGER]);
            foreach ($rows as $row) {
                $out[(int) $row['id']] = ($out[(int) $row['id']] ?? 0) + (int) $row['n'];
            }
        }

        return $out;
    }

    private function totals(array $groups): array
    {
        $totals = ['groups' => count($groups), 'duplicates' => 0, 'products_before' => 0, 'products_after' => count($groups), 'order_items' => 0, 'parent_order_items' => 0, 'stock_rows' => 0, 'suppliers' => 0];
        foreach ($groups as $group) {
            $totals['duplicates'] += count($group['duplicates']);
            $totals['products_before'] += 1 + count($group['duplicates']);
            foreach ($group['duplicates'] as $duplicate) {
                $totals['order_items'] += $duplicate['order_items'];
                $totals['parent_order_items'] += $duplicate['parent_order_items'];
                $totals['stock_rows'] += $duplicate['stock_rows'];
                $totals['suppliers'] += $duplicate['suppliers'];
            }
        }

        return $totals;
    }

    private function mergedIntoFieldId(): int
    {
        return (int) $this->extraDataService->discoveryExtraFields(self::FIELD_MERGED_INTO, self::CONTEXT, '{}', 'text')->getId();
    }

    private function writeConfig(People $company, array $value): void
    {
        $config = $this->configService->discoveryConfig($company, self::CONFIG_MERGE);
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
