<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Service\ConfigService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stock the ERP sends to Amazon and the stock it takes out when Amazon sells (api-platform-integration#613).
 *
 * - Source = ONE own warehouse per company: config "amazon-stock-inventories" {"own": id}; without it, the "own"
 *   warehouse already linked to Mercado Livre ("mercado-livre-stock-inventories"). The Full warehouse is never summed.
 * - A product without a row in that warehouse is skipped, never sent as zero.
 * - Automatic pushes only while "marketplace-stock-master" is "erp" (same switch as Mercado Livre).
 */
class AmazonSpStockSource
{
    public const CONFIG_INVENTORIES = 'amazon-stock-inventories';
    public const CONFIG_ML_INVENTORIES = 'mercado-livre-stock-inventories';
    public const CONFIG_STOCK_MASTER = 'marketplace-stock-master';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
    ) {
    }

    public function ownInventoryId(People $company): ?int
    {
        foreach ([self::CONFIG_INVENTORIES, self::CONFIG_ML_INVENTORIES] as $key) {
            $value = $this->configService->getConfig($company, $key);
            $decoded = is_string($value) ? json_decode($value, true) : null;
            $id = (int) (is_array($decoded) ? ($decoded['own'] ?? 0) : 0);
            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    public function isErpMaster(People $company): bool
    {
        $value = strtolower(trim(trim((string) ($this->configService->getConfig($company, self::CONFIG_STOCK_MASTER) ?? '')), '"'));

        return $value === 'erp';
    }

    /**
     * @param list<string> $skus optional subset; empty = every active product with SKU
     * @param list<int> $productIds optional subset by product
     * @return array<string, int> sku => available quantity of the own warehouse
     */
    public function quantities(People $company, array $skus = [], int $limit = 500, array $productIds = []): array
    {
        $inventoryId = $this->ownInventoryId($company);
        if ($inventoryId === null) {
            return [];
        }
        $sql = 'SELECT p.sku AS sku, pi.available AS available
                  FROM product p JOIN product_inventory pi ON pi.product_id = p.id AND pi.inventory_id = :inventory
                 WHERE p.company_id = :company AND p.active = 1 AND p.sku IS NOT NULL AND p.sku <> \'\'';
        $params = ['inventory' => $inventoryId, 'company' => (int) $company->getId()];
        $types = [];
        $skus = array_values(array_filter(array_map(static fn ($sku): string => trim((string) $sku), $skus)));
        if ($skus !== []) {
            $sql .= ' AND p.sku IN (:skus)';
            $params['skus'] = $skus;
            $types['skus'] = ArrayParameterType::STRING;
        }
        $productIds = array_values(array_filter(array_map('intval', $productIds)));
        if ($productIds !== []) {
            $sql .= ' AND p.id IN (:ids)';
            $params['ids'] = $productIds;
            $types['ids'] = ArrayParameterType::INTEGER;
        }
        $sql .= ' ORDER BY p.id LIMIT ' . max(1, $limit);
        $quantities = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $quantities[trim((string) $row['sku'])] ??= max(0, (int) $row['available']);
        }

        return $quantities;
    }

    /** Adds $delta (negative = sale) to the product row of the warehouse. */
    public function move(int $inventoryId, int $productId, float $delta): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
             VALUES (:inventory, :product, :delta, 0, 0, 0, 0, 0)
             ON DUPLICATE KEY UPDATE available = available + VALUES(available)',
            ['inventory' => $inventoryId, 'product' => $productId, 'delta' => $delta]
        );
    }

    public function product(People $company, string $sku): ?Product
    {
        $product = $this->entityManager->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => trim($sku)]);

        return $product instanceof Product ? $product : null;
    }

    /**
     * What to do with one sold item: "out" once while the order is live, "restore" once (same warehouse) when it is
     * cancelled, null otherwise. $out = warehouse the item already left (0 = not yet).
     */
    public static function decideMove(string $remoteStatus, int $inventoryId, int $out, bool $restored): ?string
    {
        $status = strtolower($remoteStatus);
        $canceled = in_array($status, ['canceled', 'cancelled', 'unfulfillable'], true);
        if ($out === 0) {
            return $inventoryId > 0 && !$canceled && $status !== '' && !str_starts_with($status, 'pending') ? 'out' : null;
        }

        return $canceled && !$restored ? 'restore' : null;
    }
}
