<?php

namespace ControleOnline\Service\ProductAssistant;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Service\DisplayRoutingRules;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\Picking\PickingProductLookup;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the product assistant shows for a scanned code (app-community#2141, api-platform-integration#564).
 *
 * The code is resolved like the picking scan (PickingProductLookup: internal P<id>, EAN/GTIN, SKU); a code
 * that is no product is tried as a Mercado Livre shipment label, and the assistant shows the label's product.
 * Read only: unlike the picking/packing scan, it never syncs a shipment or records anything.
 */
class ProductAssistantService
{
    private const OPEN_PURCHASE_REAL_STATUSES = ['open', 'pending'];
    private const LAST_PURCHASES = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PickingProductLookup $productLookup,
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    public function scan(People $company, string $code): array
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 200) {
            return ['found' => false, 'reason' => 'unknown_code', 'code' => $code];
        }

        [$candidates, $source] = $this->productLookup->candidates($company, $code);
        $label = null;
        if ($candidates === []) {
            $label = $this->label($company, $code);
            if ($label === null || $label['products'] === []) {
                return ['found' => false, 'reason' => 'unknown_code', 'code' => $code];
            }
            $candidates = [['product_id' => $label['products'][0]['product_id'], 'variation_id' => '']];
            $source = 'label';
        }

        $productId = (int) $candidates[0]['product_id'];
        $product = $this->entityManager->getRepository(Product::class)->find($productId);
        if (!$product instanceof Product || $product->getCompany()?->getId() !== $company->getId()) {
            return ['found' => false, 'reason' => 'unknown_code', 'code' => $code];
        }

        $companyId = (int) $company->getId();
        $stockRows = $this->stockRows($companyId, $productId);
        $openPurchases = $this->openPurchases($companyId, $productId);
        $lookup = $this->productLookup->lookup($company, $productId, (string) $candidates[0]['variation_id']);

        return [
            'found' => true,
            'code' => $code,
            'source' => $source,
            'product' => [
                'id' => $productId,
                'variation_id' => (string) $candidates[0]['variation_id'],
                'name' => (string) $product->getProduct(),
                'sku' => (string) $product->getSku(),
                'unity' => $this->unity($productId),
                'price' => round((float) $product->getPrice(), 2),
                // The app resolves the photo by product id (ui-ppc useProductCoverUrls), as the displays do.
                'image' => null,
                'barcodes' => $lookup['barcodes'] ?? [],
            ],
            'label' => $label === null ? null : [
                'code' => $code,
                'order_id' => $label['order_id'],
                'quantity' => $label['products'][0]['quantity'],
                'products' => $label['products'],
            ],
            'stock' => ProductAssistantRules::stock($stockRows),
            'purchased' => $openPurchases,
            'suggestion' => ProductAssistantRules::suggestion(
                array_values(array_filter($stockRows, static fn (array $row): bool => !$row['fulfillment'] && ($row['type'] ?? '') !== 'damaged')),
                $openPurchases
            ),
            // Addressing (shelf/aisle) does not exist yet; the app shows "Onde está" only when this has rows.
            'addresses' => [],
            'suppliers' => $this->suppliers($companyId, $productId),
            'last_purchases' => $this->lastPurchases($companyId, $productId),
        ];
    }

    /** @return ?array{order_id: int, products: list<array{product_id: int, name: string, quantity: float}>} */
    private function label(People $company, string $code): ?array
    {
        $parsed = MercadoLivreShipmentSummary::parseScanCode($code);
        if ($parsed === null) {
            return null;
        }

        try {
            // The shipment lookups moved to MercadoLivreOrderShipmentStore (shipments()) on dev; master still
            // has them on MercadoLivreService. Same signatures on both.
            $shipments = method_exists($this->mercadoLivreService, 'shipments')
                ? $this->mercadoLivreService->shipments()
                : $this->mercadoLivreService;
            $order = $parsed['type'] === 'invoice_key'
                ? $shipments->findOrderByInvoiceKey($parsed['value'])
                : $shipments->findOrderByShipmentId($parsed['value']);
        } catch (\Throwable) {
            return null;
        }
        if (!$order instanceof Order || $order->getProvider()?->getId() !== $company->getId()) {
            return null;
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT op.product_id, p.product AS name, SUM(op.quantity) AS quantity
               FROM order_product op INNER JOIN product p ON p.id = op.product_id
              WHERE op.order_id = :order AND op.order_product_id IS NULL AND p.company_id = :company
              GROUP BY op.product_id, p.product ORDER BY MIN(op.id)',
            ['order' => (int) $order->getId(), 'company' => (int) $company->getId()]
        );

        return [
            'order_id' => (int) $order->getId(),
            'products' => array_map(static fn (array $row): array => [
                'product_id' => (int) $row['product_id'],
                'name' => (string) $row['name'],
                'quantity' => (float) $row['quantity'],
            ], $rows),
        ];
    }

    private function stockRows(int $companyId, int $productId): array
    {
        try {
            $rows = $this->connection()->fetchAllAssociative(
                'SELECT pi.inventory_id, i.inventory AS name, i.type, pi.available, pi.sales AS reserved, pi.transit,
                        pi.purchases, pi.minimum, pi.maximum
                   FROM product_inventory pi INNER JOIN inventory i ON i.id = pi.inventory_id
                  WHERE pi.product_id = :product AND i.people_id = :company ORDER BY i.id',
                ['product' => $productId, 'company' => $companyId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return [];
        }

        return array_map(static fn (array $row): array => $row + [
            'fulfillment' => DisplayRoutingRules::isFulfillmentInventory((string) $row['type'], (string) $row['name']),
        ], $rows);
    }

    private function openPurchases(int $companyId, int $productId): float
    {
        return (float) $this->connection()->fetchOne(
            'SELECT COALESCE(SUM(op.quantity), 0) FROM order_product op
               INNER JOIN orders o ON o.id = op.order_id INNER JOIN status s ON s.id = o.status_id
              WHERE o.client_id = :company AND o.order_type = :type AND op.product_id = :product
                AND op.order_product_id IS NULL AND s.real_status IN (:statuses)',
            ['company' => $companyId, 'type' => 'purchase', 'product' => $productId, 'statuses' => self::OPEN_PURCHASE_REAL_STATUSES],
            ['statuses' => ArrayParameterType::STRING]
        );
    }

    private function suppliers(int $companyId, int $productId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT pp.people_id AS id, COALESCE(NULLIF(pe.alias, ''), pe.name) AS name, pp.cost_price, pp.lead_time_days,
                    (SELECT op.price FROM order_product op INNER JOIN orders o ON o.id = op.order_id
                      WHERE o.client_id = :company AND o.provider_id = pp.people_id AND o.order_type = 'purchase'
                        AND op.product_id = :product AND op.price > 0 ORDER BY o.order_date DESC, op.id DESC LIMIT 1) AS last_price,
                    (SELECT MAX(o.order_date) FROM order_product op INNER JOIN orders o ON o.id = op.order_id
                      WHERE o.client_id = :company AND o.provider_id = pp.people_id AND o.order_type = 'purchase'
                        AND op.product_id = :product) AS last_date
               FROM product_people pp INNER JOIN people pe ON pe.id = pp.people_id
              WHERE pp.product_id = :product ORDER BY pp.priority, pe.name",
            ['company' => $companyId, 'product' => $productId]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'cost_price' => $row['cost_price'] !== null ? (float) $row['cost_price'] : null,
            'lead_time_days' => $row['lead_time_days'] !== null ? (int) $row['lead_time_days'] : null,
            'last_price' => $row['last_price'] !== null ? (float) $row['last_price'] : null,
            'last_date' => $row['last_date'] !== null ? substr((string) $row['last_date'], 0, 10) : null,
        ], $rows);
    }

    private function lastPurchases(int $companyId, int $productId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT o.id AS order_id, o.order_date, COALESCE(NULLIF(pe.alias, ''), pe.name) AS supplier,
                    SUM(op.quantity) AS quantity, MAX(op.price) AS price, s.status, s.real_status
               FROM order_product op INNER JOIN orders o ON o.id = op.order_id
               INNER JOIN status s ON s.id = o.status_id LEFT JOIN people pe ON pe.id = o.provider_id
              WHERE o.client_id = :company AND o.order_type = 'purchase' AND op.product_id = :product AND op.order_product_id IS NULL
              GROUP BY o.id, o.order_date, pe.alias, pe.name, s.status, s.real_status
              ORDER BY o.order_date DESC, o.id DESC LIMIT " . self::LAST_PURCHASES,
            ['company' => $companyId, 'product' => $productId]
        );

        return array_map(static fn (array $row): array => [
            'order_id' => (int) $row['order_id'],
            'date' => $row['order_date'] !== null ? substr((string) $row['order_date'], 0, 10) : null,
            'supplier' => $row['supplier'] !== null ? (string) $row['supplier'] : null,
            'quantity' => (float) $row['quantity'],
            'price' => $row['price'] !== null ? (float) $row['price'] : null,
            'status' => (string) $row['status'],
            'real_status' => (string) $row['real_status'],
        ], $rows);
    }

    private function unity(int $productId): ?string
    {
        $unity = $this->connection()->fetchOne(
            'SELECT pu.product_unit FROM product p LEFT JOIN product_unity pu ON pu.id = p.product_unity_id WHERE p.id = ?',
            [$productId]
        );

        return $unity !== false && $unity !== null ? (string) $unity : null;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
