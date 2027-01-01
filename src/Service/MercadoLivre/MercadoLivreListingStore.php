<?php

namespace ControleOnline\Service\MercadoLivre;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Listings of a product besides the one in its extra_data (app-community#2343): a listing is not the product,
 * and one product can have many. Table mercadolivre_listing, one row per listing (ML item id) with the data
 * of that listing (user_product_id, inventory_id, logistic_type, pricing_automation_*, stock_pushed_at...).
 *
 * Reads answer empty while the table does not exist yet (code published before the migration ran).
 */
class MercadoLivreListingStore
{
    private const CONTEXT = 'MercadoLivre';
    private const MERGED_INTO = 'merged_into';
    private const TABLE = 'mercadolivre_listing';

    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    /** Product of an additional listing, or null. Rows of a deleted product are ignored. */
    public function productIdByItem(string $itemId, ?int $companyId = null): ?int
    {
        $sql = 'SELECT l.product_id FROM ' . self::TABLE . ' l JOIN product p ON p.id = l.product_id WHERE l.item_id = ?';
        $params = [trim($itemId)];
        if ($companyId !== null) {
            $sql .= ' AND l.company_id = ?';
            $params[] = $companyId;
        }
        $id = (int) $this->read(fn (Connection $db) => $db->fetchOne($sql . ' ORDER BY l.id DESC LIMIT 1', $params), 0);

        return $id > 0 ? $id : null;
    }

    /** @return list<string> additional listings of a product */
    public function itemsByProduct(int $productId): array
    {
        return array_map('strval', $this->read(fn (Connection $db) => $db->fetchFirstColumn(
            'SELECT item_id FROM ' . self::TABLE . ' WHERE product_id = ? ORDER BY id',
            [$productId]
        ), []));
    }

    /** @return list<array{product_id: int, product: string, sku: ?string, active: int, item_id: string, data: array<string, string>}> */
    public function listings(int $companyId): array
    {
        $rows = $this->read(fn (Connection $db) => $db->fetchAllAssociative(
            'SELECT l.product_id, p.product, p.sku, p.active, l.item_id, l.data
               FROM ' . self::TABLE . ' l JOIN product p ON p.id = l.product_id
              WHERE l.company_id = ? ORDER BY l.product_id, l.id',
            [$companyId]
        ), []);

        return array_map(static fn (array $row): array => [
            'product_id' => (int) $row['product_id'],
            'product' => (string) $row['product'],
            'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
            'active' => (int) $row['active'],
            'item_id' => (string) $row['item_id'],
            'data' => self::decode($row['data']),
        ], $rows);
    }

    /**
     * Rows of linkedListings() queries (product_id, item_id, ...) plus the additional listings not in them.
     *
     * @param list<array<string, mixed>> $linked
     * @return list<array<string, mixed>>
     */
    public function withAdditional(array $linked, int $companyId): array
    {
        $known = [];
        foreach ($linked as $row) {
            $known[(string) $row['item_id']] = true;
        }
        foreach ($this->listings($companyId) as $listing) {
            if (!isset($known[$listing['item_id']])) {
                unset($listing['data']);
                $linked[] = $listing;
            }
        }

        return $linked;
    }

    /** Data of an additional listing of the product, or null when the listing is not one. */
    public function data(int $productId, string $itemId): ?array
    {
        $raw = $this->read(fn (Connection $db) => $db->fetchOne(
            'SELECT data FROM ' . self::TABLE . ' WHERE product_id = ? AND item_id = ?',
            [$productId, trim($itemId)]
        ), false);

        return is_string($raw) ? self::decode($raw) : null;
    }

    /** @param array<string, ?string> $values merged into the data of the listing; empty clears the field */
    public function update(int $productId, string $itemId, array $values): void
    {
        $data = $this->data($productId, $itemId);
        if ($data === null) {
            return;
        }
        foreach ($values as $field => $value) {
            if (trim((string) $value) === '') {
                unset($data[$field]);
            } else {
                $data[$field] = trim((string) $value);
            }
        }
        $this->connection()->executeStatement(
            'UPDATE ' . self::TABLE . ' SET data = ?, updated_at = ? WHERE product_id = ? AND item_id = ?',
            [self::encode($data), date('Y-m-d H:i:s'), $productId, trim($itemId)]
        );
    }

    /** Main product of a duplicate whose listing was moved, while the duplicate stays inactive. */
    public function mainOfOrigin(int $productId): ?int
    {
        $id = (int) $this->read(fn (Connection $db) => $db->fetchOne(
            'SELECT l.product_id FROM ' . self::TABLE . ' l JOIN product o ON o.id = l.origin_product_id
              WHERE l.origin_product_id = ? AND o.active = 0 ORDER BY l.id DESC LIMIT 1',
            [$productId]
        ), 0);

        return $id > 0 ? $id : null;
    }

    /**
     * Duplicates of the company still holding their listing link (extra_data "merged_into"). Nothing is written.
     * "skip" says why one is left as it is: active_product, missing_listing_id or main_product_not_found.
     *
     * @return list<array{product_id: int, main: int, item_id: string, fields: array<string, string>, skip: ?string}>
     */
    public function holders(int $companyId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT de.entity_id AS product_id, p.active
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = ? AND ef.field_name = ? AND de.entity_name = 'Product' AND p.company_id = ?
              ORDER BY de.entity_id",
            [self::CONTEXT, self::MERGED_INTO, $companyId]
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['product_id'];
            if (isset($out[$id])) {
                continue;
            }
            $fields = self::fields($this->extraRows($id));
            $main = $this->mainProduct($id, $companyId);
            $itemId = self::itemId($fields);
            unset($fields[self::MERGED_INTO]);
            $out[$id] = [
                'product_id' => $id,
                'main' => $main,
                'item_id' => $itemId,
                'fields' => $fields,
                'skip' => (int) $row['active'] !== 0 ? 'active_product'
                    : ($main === 0 ? 'main_product_not_found' : ($itemId === '' ? 'missing_listing_id' : null)),
            ];
        }

        return array_values($out);
    }

    /**
     * Moves the listing link of a duplicate to the main product: its data goes to the listing row and no
     * MercadoLivre extra_data stays on the duplicate. Call inside a transaction.
     *
     * @return array<string, mixed>|null what restore() needs; null (nothing written) without a listing id
     */
    public function move(int $companyId, int $duplicate, int $main): ?array
    {
        $rows = $this->extraRows($duplicate);
        $fields = self::fields($rows);
        $itemId = self::itemId($fields);
        if ($itemId === '' || $main <= 0 || $main === $duplicate) {
            return null;
        }
        unset($fields[self::MERGED_INTO]);

        $db = $this->connection();
        $previous = $db->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE company_id = ? AND item_id = ?', [$companyId, $itemId]);
        $now = date('Y-m-d H:i:s');
        if ($previous === false) {
            $db->insert(self::TABLE, [
                'company_id' => $companyId, 'product_id' => $main, 'item_id' => $itemId, 'origin_product_id' => $duplicate,
                'data' => self::encode($fields), 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $db->update(self::TABLE, [
                'product_id' => $main, 'origin_product_id' => $duplicate,
                'data' => self::encode(array_merge(self::decode($previous['data']), $fields)), 'updated_at' => $now,
            ], ['id' => $previous['id']]);
        }
        foreach ($rows as $row) {
            $db->delete('extra_data', ['id' => $row['id']]);
        }
        foreach ($rows as &$row) {
            unset($row['field_name']);
        }

        return ['product_id' => $duplicate, 'main' => $main, 'item_id' => $itemId, 'company_id' => $companyId,
            'extra_data' => $rows, 'previous_listing' => $previous === false ? null : $previous];
    }

    /** Undoes move() from its record. */
    public function restore(array $record): void
    {
        $db = $this->connection();
        $db->delete(self::TABLE, ['company_id' => (int) $record['company_id'], 'item_id' => (string) $record['item_id']]);
        if (is_array($record['previous_listing'] ?? null)) {
            $db->insert(self::TABLE, $record['previous_listing']);
        }
        foreach ($record['extra_data'] as $row) {
            $db->insert('extra_data', $row);
        }
    }

    /** Additional listings of a product follow it into another one. @return list<int> row ids, for repointBack() */
    public function repoint(int $from, int $to): array
    {
        $ids = array_map('intval', $this->read(fn (Connection $db) => $db->fetchFirstColumn('SELECT id FROM ' . self::TABLE . ' WHERE product_id = ?', [$from]), []));
        foreach ($ids as $id) {
            $this->connection()->update(self::TABLE, ['product_id' => $to], ['id' => $id]);
        }

        return $ids;
    }

    /** @param list<int> $ids */
    public function repointBack(array $ids, int $productId): void
    {
        foreach ($ids as $id) {
            $this->connection()->update(self::TABLE, ['product_id' => $productId], ['id' => (int) $id]);
        }
    }

    /** Main product the "merged_into" chain of a duplicate ends in (same company), or 0. */
    private function mainProduct(int $productId, int $companyId): int
    {
        $current = $productId;
        $seen = [];
        while (!isset($seen[$current])) {
            $seen[$current] = true;
            $next = (int) (self::fields($this->extraRows($current))[self::MERGED_INTO] ?? 0);
            if ($next <= 0) {
                $owner = (int) $this->connection()->fetchOne('SELECT company_id FROM product WHERE id = ?', [$current]);

                return $current !== $productId && $owner === $companyId ? $current : 0;
            }
            $current = $next;
        }

        return 0;
    }

    /** @return list<array<string, mixed>> MercadoLivre extra_data rows of a product, with field_name */
    private function extraRows(int $productId): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT de.*, ef.field_name FROM extra_data de JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE ef.context = ? AND de.entity_name = 'Product' AND de.entity_id = ? ORDER BY de.id",
            [self::CONTEXT, $productId]
        );
    }

    /** @return array<string, string> field => latest non-empty value */
    private static function fields(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (trim((string) $row['data_value']) !== '') {
                $out[(string) $row['field_name']] = trim((string) $row['data_value']);
            }
        }

        return $out;
    }

    private static function itemId(array $fields): string
    {
        return (string) ($fields['id'] ?? $fields['code'] ?? '');
    }

    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
    }

    /** @return array<string, string> */
    private static function decode(mixed $raw): array
    {
        $data = json_decode((string) $raw, true);

        return is_array($data) ? $data : [];
    }

    private function read(callable $query, mixed $missing): mixed
    {
        try {
            return $query($this->connection());
        } catch (TableNotFoundException) {
            return $missing;
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
