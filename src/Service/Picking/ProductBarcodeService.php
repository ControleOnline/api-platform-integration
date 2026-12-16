<?php

namespace ControleOnline\Service\Picking;

use ControleOnline\Entity\People;
use ControleOnline\Entity\ProductBarcode;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Product barcodes (table product_barcode), api-platform-integration#274. Generic: any marketplace or the
 * operator can add codes; lookups are always limited to the products of one company.
 */
class ProductBarcodeService
{
    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    /**
     * Stores the GTINs of a Mercado Livre listing for its ERP product.
     *
     * @return int how many codes the listing carries
     */
    public function syncMercadoLivreItem(int $productId, array $item): int
    {
        $codes = PickingRules::mercadoLivreGtins($item);
        try {
            foreach ($codes as $row) {
                $this->store($productId, $row['variation_id'], $row['variation'], $row['code'], ProductBarcode::SOURCE_MERCADO_LIVRE);
            }
        } catch (\Doctrine\DBAL\Exception $exception) {
            // Barcodes are a helper of the picking display: a failure here never stops the listing import.
            return 0;
        }

        return count($codes);
    }

    /** Idempotent insert of one code. */
    public function store(int $productId, string $variationId, ?string $variation, string $code, string $source): void
    {
        $code = PickingRules::normalizeBarcode($code);
        if ($productId <= 0 || $code === '' || strlen($code) > 64) {
            return;
        }

        $this->connection()->executeStatement(
            'INSERT INTO product_barcode (product_id, variation_id, variation, code, source, created_at)
             VALUES (:product, :variation_id, :variation, :code, :source, NOW())
             ON DUPLICATE KEY UPDATE variation = COALESCE(VALUES(variation), variation)',
            [
                'product' => $productId,
                'variation_id' => mb_substr(trim($variationId), 0, 64),
                'variation' => $variation !== null && trim($variation) !== '' ? mb_substr(trim($variation), 0, 255) : null,
                'code' => $code,
                'source' => $source,
            ]
        );
    }

    /**
     * Products of the company that carry this code.
     *
     * @return list<array{product_id: int, variation_id: string}>
     */
    public function find(People $company, string $code): array
    {
        $code = PickingRules::normalizeBarcode($code);
        if ($code === '') {
            return [];
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT b.product_id, b.variation_id
               FROM product_barcode b
               JOIN product p ON p.id = b.product_id
              WHERE b.code = :code AND p.company_id = :company',
            ['code' => $code, 'company' => (int) $company->getId()]
        );

        return array_map(static fn (array $row): array => [
            'product_id' => (int) $row['product_id'],
            'variation_id' => (string) $row['variation_id'],
        ], $rows);
    }

    /**
     * Codes of these products, for the display (shown on the product screen).
     *
     * @param list<int> $productIds
     * @return array<int, list<array{variation_id: string, code: string}>>
     */
    public function codesOf(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if ($productIds === []) {
            return [];
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT product_id, variation_id, code FROM product_barcode WHERE product_id IN (:ids) ORDER BY id',
            ['ids' => $productIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['product_id']][] = ['variation_id' => (string) $row['variation_id'], 'code' => (string) $row['code']];
        }

        return $out;
    }

    /**
     * Products of the company and how many of them carry at least one code.
     *
     * @return array{products: int, with_barcode: int}
     */
    public function coverage(People $company, ?array $productIds = null): array
    {
        $params = ['company' => (int) $company->getId()];
        $types = [];
        $filter = '';
        if ($productIds !== null) {
            $params['ids'] = array_values(array_map('intval', $productIds)) ?: [0];
            $types['ids'] = ArrayParameterType::INTEGER;
            $filter = ' AND p.id IN (:ids)';
        }

        $row = $this->connection()->fetchAssociative(
            "SELECT COUNT(*) AS products,
                    SUM(EXISTS(SELECT 1 FROM product_barcode b WHERE b.product_id = p.id)) AS with_barcode
               FROM product p
              WHERE p.company_id = :company AND p.type = 'product'" . $filter,
            $params,
            $types
        ) ?: [];

        return ['products' => (int) ($row['products'] ?? 0), 'with_barcode' => (int) ($row['with_barcode'] ?? 0)];
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
