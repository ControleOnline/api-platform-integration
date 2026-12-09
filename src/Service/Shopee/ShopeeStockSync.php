<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductInventory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Pushes the local available stock of the company products to its Shopee shop.
 * Local products are matched by SKU against item_sku (no variations) or
 * model_sku (variations). Unchanged quantities are skipped to save API quota.
 */
class ShopeeStockSync
{
    public const MAX_PRODUCTS = 2000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeeProductOperations $products,
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeWriteAudit $audit,
    ) {
    }

    /** @param list<string> $skus optional subset; empty = every product with SKU */
    public function syncStock(People $company, array $skus = [], int $limit = 500): array
    {
        $limit = max(1, min(self::MAX_PRODUCTS, $limit));
        $quantities = $this->localQuantities($company, $skus, $limit);
        if ($quantities === []) {
            return ['success' => false, 'error' => 'no_products_with_sku'];
        }
        $catalog = $this->products->skuIndex($company, self::MAX_PRODUCTS);
        if (empty($catalog['success'])) {
            return ['success' => false, 'error' => $catalog['error'] ?? 'catalog_scan_failed'];
        }
        $byItem = [];
        $unchanged = 0;
        $unmatched = [];
        foreach ($quantities as $sku => $quantity) {
            $targets = $catalog['index'][(string) $sku] ?? [];
            if ($targets === []) {
                $unmatched[] = (string) $sku;
                continue;
            }
            foreach ($targets as $target) {
                if ($target['stock'] === $quantity) {
                    $unchanged++;
                    continue;
                }
                $byItem[$target['item_id']][$target['model_id']] = $quantity;
            }
        }
        $updated = 0;
        $failures = [];
        foreach ($byItem as $itemId => $stocks) {
            $result = $this->products->updateStockList($company, (int) $itemId, $stocks, 'sync_stock');
            if (!empty($result['success'])) {
                $updated += count($stocks);
                continue;
            }
            $failures[] = ['item_id' => $itemId, 'error' => $result['error'] ?? 'request_failed', 'failures' => $result['failures'] ?? []];
        }
        $response = [
            'success' => $failures === [],
            'updated' => $updated,
            'unchanged' => $unchanged,
            'unmatched_skus' => array_slice($unmatched, 0, 200),
            'failures' => $failures,
            'scanned_items' => $catalog['scanned'] ?? 0,
        ];
        $this->store->storeState($company, [
            'last_stock_sync_at' => date('Y-m-d H:i:s'),
            'last_stock_sync_updated' => $updated,
        ]);
        $this->audit->record($company, 'sync_stock_summary', ['skus' => count($quantities)], $response);

        return $response;
    }

    /** @return array<string, int> sku => available quantity summed across the product inventories */
    private function localQuantities(People $company, array $skus, int $limit): array
    {
        $criteria = ['company' => $company];
        $skus = array_values(array_filter(array_map(static fn ($sku): string => trim((string) $sku), $skus)));
        if ($skus !== []) {
            $criteria['sku'] = $skus;
        }
        $quantities = [];
        $inventoryRepository = $this->entityManager->getRepository(ProductInventory::class);
        foreach ($this->entityManager->getRepository(Product::class)->findBy($criteria, ['id' => 'ASC']) as $product) {
            $sku = trim((string) $product->getSku());
            if ($sku === '' || isset($quantities[$sku])) {
                continue;
            }
            $available = 0;
            foreach ($inventoryRepository->findBy(['product' => $product]) as $row) {
                $available += max(0, (int) $row->getAvailable());
            }
            $quantities[$sku] = $available;
            if (count($quantities) >= $limit) {
                break;
            }
        }

        return $quantities;
    }
}
