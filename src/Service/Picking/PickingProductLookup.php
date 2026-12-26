<?php

namespace ControleOnline\Service\Picking;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Service\DisplayRoutingRules;
use ControleOnline\Service\MercadoLivre\MercadoLivreProductMergeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Product side of the picking scan (ui-ppc#115): which catalogue product a scanned code is (internal
 * P<id> code, EAN/GTIN or SKU) and the lookup shown when that product has nothing to pick (price and
 * stock per warehouse, Full apart). Split from MarketplacePickingService for the 500-line limit
 * (ui-ppc#116).
 */
class PickingProductLookup
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreProductMergeService $productMerge,
        private readonly ProductBarcodeService $barcodes,
    ) {}

    /**
     * What a code points at: (product, variation) candidates and where the match came from.
     *
     * @return array{0: list<array{product_id: int, variation_id: string}>, 1: string}
     */
    public function candidates(People $provider, string $code): array
    {
        $internal = PickingRules::parseInternalCode($code);
        if ($internal !== null && $this->ownsProduct($provider, $internal['product_id'])) {
            return [[['product_id' => $this->productMerge->canonicalProductId($internal['product_id']), 'variation_id' => $internal['variation_id']]], 'internal'];
        }

        $byBarcode = array_map(fn (array $row): array => [
            'product_id' => $this->productMerge->canonicalProductId($row['product_id']),
            'variation_id' => $row['variation_id'],
        ], $this->barcodes->find($provider, $code));
        if ($byBarcode !== []) {
            return [$byBarcode, 'barcode'];
        }

        $bySku = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM product WHERE company_id = :company AND sku = :sku AND type = 'product'",
            ['company' => (int) $provider->getId(), 'sku' => mb_substr($code, 0, 32)]
        );
        if ($bySku !== []) {
            return [array_map(fn ($id): array => ['product_id' => $this->productMerge->canonicalProductId((int) $id), 'variation_id' => ''], $bySku), 'sku'];
        }

        // A Mercado Livre label is not a product: unknown_code sends it to the label (packing) route of
        // the display, ui-ppc#115.
        return [[], ''];
    }

    /**
     * Product lookup shown when a scanned product has nothing to pick (ui-ppc#115): name, SKU, price and
     * the stock in each warehouse of the company, with the Full quantity apart.
     *
     * @return ?array{product_id: int, variation_id: string, name: string, sku: string, price: float, stock: array}
     */
    public function lookup(People $provider, int $productId, string $variationId = ''): ?array
    {
        $product = $this->entityManager->getRepository(Product::class)->find($productId);
        if (!$product instanceof Product) {
            return null;
        }

        try {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT pi.inventory_id, i.inventory AS name, i.type, SUM(pi.available) AS available
                   FROM product_inventory pi
                   JOIN inventory i ON i.id = pi.inventory_id
                  WHERE pi.product_id = :product AND i.people_id = :company
                  GROUP BY pi.inventory_id, i.inventory, i.type',
                ['product' => $productId, 'company' => (int) $provider->getId()]
            );
        } catch (\Doctrine\DBAL\Exception) {
            // The lookup still helps without stock (e.g. a tenant without the inventory tables).
            $rows = [];
        }

        return [
            'product_id' => (int) $product->getId(),
            'variation_id' => $variationId,
            'name' => (string) $product->getProduct(),
            'sku' => (string) $product->getSku(),
            'price' => round((float) $product->getPrice(), 2),
            'barcodes' => array_values(array_unique(array_column($this->barcodes->codesOf([$productId])[$productId] ?? [], 'code'))),
            'stock' => PickingRules::stockSummary(
                $rows,
                static fn (string $type, string $name): bool => DisplayRoutingRules::isFulfillmentInventory($type, $name)
            ),
        ];
    }

    private function ownsProduct(People $provider, int $productId): bool
    {
        $product = $this->entityManager->getRepository(Product::class)->find($productId);

        return $product instanceof Product && $product->getCompany()?->getId() === $provider->getId();
    }
}
