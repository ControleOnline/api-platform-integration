<?php

namespace ControleOnline\Service\Picking;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductBarcode;
use ControleOnline\Service\MercadoLivre\MercadoLivreProductMergeService;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use ControleOnline\Service\MercadoLivre\MercadoLivreShippingService;
use ControleOnline\Service\DisplayRoutingRules;
use ControleOnline\Service\DisplayRoutingService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Picking (separação) display, api-platform-integration#274: every product of the shipments still to send,
 * grouped by product + variation with the total to pick; a scanned code opens its group; the operator
 * types how many were picked. Optional step: the packing conference works the same without it.
 *
 * Source today: Mercado Livre label shipments (Flex, agency, collection) that are ready to ship, printable
 * or waiting for the invoice, and not packed yet. Amazon/Shopee plug in as more lines.
 *
 * Warehouse x display x integration matrix, api-platform-queue#24 /
 * api-platform-integration#386 (Luiz 19/12/2026 11:55/11:56): an item only
 * appears when the matrix allows its warehouse and channel on this display.
 * The warehouse of a line is the order item's out inventory; an item whose
 * product/listing is Full (api-platform-integration#381: listing
 * logistic_type "fulfillment" or a Full inventory_id in extra_data) belongs
 * to the company's fulfillment warehouse, whatever the shipment type (a Full
 * listing can still produce an agency/Flex shipment). With no configuration
 * the matrix default keeps Full out and everything else in, exactly as #381;
 * enabling the Full warehouse (or disabling another) is now a setting, not
 * code. A pure fulfillment shipment stays out upstream: Mercado Livre picks
 * it in its own warehouse, there is nothing to separate in the store.
 */
class MarketplacePickingService
{
    private const MAX_QUANTITY = 100000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreShippingService $shippingService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreProductMergeService $productMerge,
        private readonly ProductBarcodeService $barcodes,
        private readonly PickingLedger $ledger,
        private readonly DisplayRoutingService $routing,
    ) {}

    /**
     * The picking list: groups (pending first), totals and the coverage of barcodes.
     */
    public function board(People $provider, ?int $displayId = null): array
    {
        $lines = $this->lines($provider, $displayId);
        $groups = $this->present(PickingRules::group($lines));
        $pending = array_values(array_filter($groups, static fn (array $g): bool => !$g['complete']));

        return [
            'groups' => $groups,
            'totals' => [
                'groups' => count($groups),
                'pending_groups' => count($pending),
                'pending_units' => array_sum(array_column($pending, 'remaining')),
                'picked_groups' => count($groups) - count($pending),
                'shipments' => count(array_unique(array_column($lines, 'shipment_id'))),
                'without_barcode' => count(array_filter($groups, static fn (array $g): bool => $g['barcodes'] === [])),
            ],
            'generated_at' => date('c'),
        ];
    }

    /**
     * Resolves a scanned code against the product catalogue first (ui-ppc#115, Kim 24/12): EAN/GTIN, the
     * internal label P<id> or the SKU. A product with something left to pick opens its group; a product
     * with nothing to pick comes back as a lookup (reason not_in_list, product with price and stock).
     * A code that is no product answers unknown_code, and the display then tries it as a shipment label
     * (packing). Labels are no longer turned into picking candidates here: a label is always packing.
     *
     * @return array{found: bool, reason?: string, group?: array, choices?: list<array>, product?: array, code: string}
     */
    public function scan(People $provider, string $code, ?int $displayId = null): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['found' => false, 'reason' => 'unknown_code', 'code' => $code];
        }

        $groups = $this->present(PickingRules::group($this->lines($provider, $displayId)));
        [$candidates, $source] = $this->candidates($provider, $code);
        if ($candidates === []) {
            return ['found' => false, 'reason' => 'unknown_code', 'code' => $code];
        }

        $matches = [];
        foreach ($groups as $group) {
            foreach ($candidates as $candidate) {
                $sameProduct = $group['product_id'] === $candidate['product_id'];
                $sameVariation = $candidate['variation_id'] === '' || $candidate['variation_id'] === $group['variation_id'];
                if ($sameProduct && $sameVariation) {
                    $matches[$group['key']] = $group;
                }
            }
        }
        $matches = array_values($matches);
        $pending = array_values(array_filter($matches, static fn (array $group): bool => !$group['complete']));

        // Nothing left to pick (not in today's list, or every matching group already picked): a lookup.
        if ($pending === []) {
            return [
                'found' => false,
                'reason' => 'not_in_list',
                'code' => $code,
                'source' => $source,
                'product' => $this->lookup($provider, $candidates[0]['product_id'], $candidates[0]['variation_id']),
            ];
        }
        $matches = $pending;

        if (count($matches) === 1) {
            return ['found' => true, 'code' => $code, 'source' => $source, 'group' => $matches[0]];
        }

        // One EAN for several variations (or a label with several products): the operator picks one.
        // Unfinished groups first, so the likely answer is on the left.
        usort($matches, static fn (array $a, array $b): int => [$a['complete'], $a['variation']] <=> [$b['complete'], $b['variation']]);

        return ['found' => true, 'code' => $code, 'source' => $source, 'choices' => $matches];
    }

    /**
     * Adds (or, negative, takes back) a picked quantity of one group. Safe with several operators: the
     * group's order items are locked, the picked sums read again and the quantity spread in that
     * transaction, so nobody goes past the total. Sending the same idempotency key again changes nothing.
     *
     * @return array{applied: float, requested: float, replay: bool, group: ?array}
     */
    public function pick(People $provider, string $key, float $quantity, string $idempotencyKey, ?People $actor, ?string $device, ?int $displayId = null): array
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 60 || !preg_match('/^[\w.-]+$/', $idempotencyKey)) {
            throw new \InvalidArgumentException('invalid_idempotency_key');
        }
        if (!is_finite($quantity) || abs($quantity) > self::MAX_QUANTITY || $quantity == 0.0) {
            throw new \InvalidArgumentException('invalid_quantity');
        }

        $lines = $this->groupLines($provider, $key, $displayId);
        if ($lines === []) {
            return ['applied' => 0.0, 'requested' => $quantity, 'replay' => false, 'group' => null];
        }

        $connection = $this->ledger->connection();
        $applied = 0.0;
        $replay = false;
        try {
            $connection->transactional(function () use ($lines, $quantity, $idempotencyKey, $actor, $device, &$applied, &$replay): void {
                if ($this->ledger->hasRequest($idempotencyKey)) {
                    $replay = true;
                    return;
                }
                $ids = array_column($lines, 'order_product_id');
                $this->ledger->lockOrderProducts($ids);
                $picked = $this->ledger->pickedByOrderProduct($ids);
                foreach ($lines as &$line) {
                    $line['picked'] = $picked[$line['order_product_id']] ?? 0.0;
                }
                unset($line);

                $orderOf = array_column($lines, 'order_id', 'order_product_id');
                foreach (PickingRules::allocate($lines, $quantity) as $orderProductId => $share) {
                    $this->ledger->record((int) $orderOf[$orderProductId], $orderProductId, $share, $idempotencyKey, $actor?->getId() ? (int) $actor->getId() : null, $device);
                    $applied += $share;
                }
            });
        } catch (UniqueConstraintViolationException) {
            // The same request arrived twice at once: the other one wrote it.
            $replay = true;
            $applied = 0.0;
        }

        return [
            'applied' => $applied,
            'requested' => $quantity,
            'replay' => $replay,
            'group' => $this->findGroup($provider, $key, $displayId),
        ];
    }

    /**
     * Teaches a code to a group of the list (e.g. an EAN shared by several colours, or a product whose
     * listing has no GTIN): the next scan opens it directly.
     */
    public function learnBarcode(People $provider, string $key, string $code, ?int $displayId = null): ?array
    {
        $group = $this->findGroup($provider, $key, $displayId);
        $normalized = PickingRules::normalizeBarcode($code);
        if ($group === null || $normalized === '' || strlen($normalized) > 64) {
            return null;
        }

        $this->barcodes->store($group['product_id'], $group['variation_id'], $group['variation'] ?: null, $normalized, ProductBarcode::SOURCE_OPERATOR);

        return $this->findGroup($provider, $key, $displayId);
    }

    public function findGroup(People $provider, string $key, ?int $displayId = null): ?array
    {
        foreach ($this->present(PickingRules::group($this->groupLines($provider, $key, $displayId))) as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Order items still to pick, with what each already has.
     *
     * @return list<array>
     */
    public function lines(People $provider, ?int $displayId = null): array
    {
        $collected = $this->shippingService->collectShipments($provider, false);
        $entries = $collected['printable'];
        foreach ($collected['waiting_entries'] ?? [] as $entry) {
            // Ready to ship but waiting for the invoice: it goes out today too. Shipments Mercado Livre
            // holds for a later date (buffered) are left for their day.
            if (($entry['reason'] ?? '') === 'invoice_pending') {
                $entries[] = $entry;
            }
        }

        $lines = [];
        foreach ($entries as $entry) {
            $shipment = $entry['shipment'];
            $orders = $entry['orders'] ?? [$entry['order']];
            if (!empty($shipment['packed_at']) || $this->allPacked($orders)) {
                continue;
            }
            // Full shipment: already left out upstream (label logistic types only); kept as a guard (#381).
            if (mb_strtolower(trim((string) ($shipment['logistic_type'] ?? ''))) === 'fulfillment') {
                continue;
            }
            foreach ($orders as $order) {
                if (!$order instanceof Order || $order->getStatus()?->getRealStatus() === 'canceled') {
                    continue;
                }
                foreach ($order->getOrderProducts() as $orderProduct) {
                    if (!$orderProduct instanceof OrderProduct || $orderProduct->getOrderProduct() !== null) {
                        continue;
                    }
                    $product = $orderProduct->getProduct();
                    if (!$product instanceof Product || (float) $orderProduct->getQuantity() <= 0) {
                        continue;
                    }
                    $outInventory = $orderProduct->getOutInventory()
                        ?? (method_exists($product, 'getDefaultOutInventory') ? $product->getDefaultOutInventory() : null);
                    $lines[] = [
                        'inventory' => $outInventory ? [
                            'id' => (int) $outInventory->getId(),
                            'type' => (string) $outInventory->getType(),
                            'name' => (string) $outInventory->getInventory(),
                        ] : null,
                        'order_id' => (int) $order->getId(),
                        'order_product_id' => (int) $orderProduct->getId(),
                        'original_product_id' => (int) $product->getId(),
                        'product_id' => $this->productMerge->canonicalProductId((int) $product->getId()),
                        'variation_id' => $this->mercadoLivreService->getOrderProductVariationId($orderProduct),
                        'variation' => $this->mercadoLivreService->getOrderProductVariation($orderProduct),
                        'name' => (string) $product->getProduct(),
                        'sku' => (string) $product->getSku(),
                        'quantity' => (float) $orderProduct->getQuantity(),
                        'picked' => 0.0,
                        'handling_limit' => $shipment['handling_limit'] ?? null,
                        'mode' => MercadoLivreShipmentSummary::modeLabel($shipment),
                        'shipment_id' => (string) ($shipment['id'] ?? ''),
                        'channel' => 'mercadolivre',
                    ];
                }
            }
        }

        // Warehouse x display x integration matrix (#386): the configuration
        // decides, with the #381 behaviour as the unconfigured default.
        $full = $this->fullProductIds(array_merge(array_column($lines, 'original_product_id'), array_column($lines, 'product_id')));
        $fulfillmentInventory = $full !== [] ? $this->fulfillmentInventory($provider) : null;
        try {
            $routingRows = $this->routing->rows($provider);
        } catch (\Throwable) {
            // Matrix table not migrated yet: the default rule still applies.
            $routingRows = [];
        }
        $kept = [];
        foreach ($lines as $line) {
            $original = (int) $line['original_product_id'];
            unset($line['original_product_id']);
            $isFull = isset($full[$original]) || isset($full[(int) $line['product_id']]);
            $inventory = $isFull
                ? ($fulfillmentInventory ?? ['id' => null, 'type' => 'fulfillment', 'name' => 'Full'])
                : ($line['inventory'] ?? null);
            unset($line['inventory']);
            if (!DisplayRoutingRules::isEnabled($routingRows, $displayId, $inventory, 'mercadolivre')) {
                continue;
            }
            $kept[] = $line;
        }
        $lines = $kept;

        $picked = $this->ledger->pickedByOrderProduct(array_column($lines, 'order_product_id'));
        foreach ($lines as &$line) {
            $line['picked'] = $picked[$line['order_product_id']] ?? 0.0;
        }
        unset($line);

        return $lines;
    }

    /**
     * The company's fulfillment warehouse (depósito Full), when it has one.
     *
     * @return ?array{id: int, type: string, name: string}
     */
    private function fulfillmentInventory(People $provider): ?array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, type, inventory FROM inventory WHERE people_id = :company',
            ['company' => (int) $provider->getId()]
        );
        foreach ($rows as $row) {
            if (DisplayRoutingRules::isFulfillmentInventory((string) $row['type'], (string) $row['inventory'])) {
                return ['id' => (int) $row['id'], 'type' => (string) $row['type'], 'name' => (string) $row['inventory']];
            }
        }

        return null;
    }

    /**
     * Products whose Mercado Livre listing is Full (#381), read in one query from extra_data (context
     * MercadoLivre, fields logistic_type and inventory_id; the latest row of each field wins).
     *
     * @param list<int> $productIds
     * @return array<int, true> product id => true
     */
    private function fullProductIds(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if ($productIds === []) {
            return [];
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id, ef.field_name, de.data_value
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE de.entity_name = 'Product'
                AND ef.context = :context
                AND ef.field_name IN ('logistic_type', 'inventory_id')
                AND de.entity_id IN (:ids)
              ORDER BY de.id ASC",
            ['context' => 'MercadoLivre', 'ids' => array_map('strval', $productIds)],
            ['ids' => ArrayParameterType::STRING]
        );

        $marks = [];
        foreach ($rows as $row) {
            // Ascending ids: a later row of the same field overrides an older one.
            $marks[(int) $row['entity_id']][(string) $row['field_name']] = (string) $row['data_value'];
        }

        $full = [];
        foreach ($marks as $productId => $fields) {
            if (PickingRules::isFullProduct($fields['logistic_type'] ?? null, $fields['inventory_id'] ?? null)) {
                $full[$productId] = true;
            }
        }

        return $full;
    }

    /** @return list<array> lines of one group */
    private function groupLines(People $provider, string $key, ?int $displayId = null): array
    {
        return array_values(array_filter(
            $this->lines($provider, $displayId),
            static fn (array $line): bool => PickingRules::groupKey((int) $line['product_id'], (string) $line['variation_id'], (string) $line['variation']) === $key
        ));
    }

    /**
     * What a code points at: (product, variation) candidates and where the match came from.
     *
     * @return array{0: list<array{product_id: int, variation_id: string}>, 1: string}
     */
    private function candidates(People $provider, string $code): array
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
    private function lookup(People $provider, int $productId, string $variationId = ''): ?array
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

    /** @param list<Order> $orders */
    private function allPacked(array $orders): bool
    {
        foreach ($orders as $order) {
            if (empty(MercadoLivreService::readOrderShipment($order)['packed_at'])) {
                return false;
            }
        }

        return $orders !== [];
    }

    /**
     * Adds what the display shows to each group: the barcodes, the variation as label/value pairs.
     *
     * @param list<array> $groups
     * @return list<array>
     */
    private function present(array $groups): array
    {
        $codes = $this->barcodes->codesOf(array_column($groups, 'product_id'));
        foreach ($groups as &$group) {
            $group['barcodes'] = array_values(array_unique(array_map(
                static fn (array $row): string => $row['code'],
                array_filter($codes[$group['product_id']] ?? [], static fn (array $row): bool => $row['variation_id'] === '' || $row['variation_id'] === $group['variation_id'])
            )));
            $group['variations'] = self::splitVariation($group['variation']);
            $group['total'] = round($group['total'], 3);
            $group['picked'] = round($group['picked'], 3);
            $group['remaining'] = round($group['remaining'], 3);
        }
        unset($group);

        return $groups;
    }

    /** "Cor: Preto · Voltagem: 220 V" → [{label: Cor, value: Preto}, …]. */
    public static function splitVariation(string $variation): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode('·', $variation))) as $part) {
            $pieces = array_map('trim', explode(':', $part, 2));
            $out[] = count($pieces) === 2 ? ['label' => $pieces[0], 'value' => $pieces[1]] : ['label' => '', 'value' => $pieces[0]];
        }

        return $out;
    }
}
