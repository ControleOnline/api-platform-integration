<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Operator maintenance of the Mercado Livre price automation, run only by mercadolivre:pricing:sync (never by a
 * routine): snapshot/restore of the listing prices, relink of closed listings and the floor refresh of relinked
 * products. Split from MercadoLivrePricingAutomationService (api-platform-integration#664), which keeps the price
 * decision of the single price routine.
 */
class MercadoLivrePricingMaintenanceService
{
    private const CONTEXT = 'MercadoLivre';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ExtraDataService $extraDataService,
        private readonly ConfigService $configService,
        private readonly MercadoLivrePricingAutomationService $pricing,
    ) {}

    /**
     * Closed listings of the products with auto price, and the safe relink to the active listing of the same
     * product (same SELLER_SKU/seller_custom_field or user product, one candidate, not linked to another product).
     */
    public function relinkClosed(People $company, bool $dryRun = true): array
    {
        $sellerId = trim((string) ($this->configService->getConfig($company, 'mercado-livre-user-id') ?? ''), "\" \n");
        // item id => owner product, and duplicate => main product (merge-duplicates "merged_into").
        $owners = [];
        $mergedInto = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id, de.data_value, ef.field_name FROM extra_data de INNER JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE ef.context = ? AND ef.field_name IN ('id', 'merged_into') AND de.entity_name = 'Product' ORDER BY de.id",
            [self::CONTEXT]
        ) as $row) {
            if ($row['field_name'] === 'id') {
                $owners[(string) $row['data_value']] = (int) $row['entity_id'];
            } elseif (is_numeric($row['data_value'])) {
                $mergedInto[(int) $row['entity_id']] = (int) $row['data_value'];
            }
        }
        foreach ((new MercadoLivreListingStore($this->entityManager))->listings((int) $company->getId()) as $listing) {
            $owners[$listing['item_id']] ??= $listing['product_id'];
        }
        $linked = array_map('strval', array_keys($owners));
        $summary = ['closed' => 0, 'relinked' => 0, 'would_relink' => 0, 'not_safe' => 0, 'dry_run' => $dryRun, 'results' => []];
        foreach ($this->pricing->eligibleProductIds($company) as $productId) {
            $itemId = $this->pricing->remoteItemId($productId);
            if ($itemId === '') {
                continue;
            }
            $closed = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,status,title,user_product_id,seller_custom_field,attributes']], $company);
            if (!is_array($closed) || ($closed['status'] ?? '') !== 'closed') {
                continue;
            }
            $summary['closed']++;
            $sku = MercadoLivrePricingAutomation::itemSku($closed);
            $up = trim((string) ($closed['user_product_id'] ?? ''));
            $ids = [];
            if ($sellerId !== '') {
                $queries = [];
                if ($sku !== '') {
                    $queries[] = ['seller_sku' => $sku];
                    $queries[] = ['sku' => $sku];
                }
                if ($up !== '') {
                    $queries[] = ['user_product_id' => $up];
                }
                foreach ($queries as $query) {
                    $search = $this->client->requestApi('GET', '/users/' . rawurlencode($sellerId) . '/items/search', ['query' => $query], $company);
                    foreach ((array) ($search['results'] ?? []) as $id) {
                        $ids[(string) $id] = true;
                    }
                }
            }
            unset($ids[$itemId]);
            $candidates = [];
            foreach (array_keys($ids) as $id) {
                $body = $this->client->requestApi('GET', '/items/' . rawurlencode((string) $id), ['query' => ['attributes' => 'id,status,title,user_product_id,seller_custom_field,attributes']], $company);
                if (is_array($body) && isset($body['id'])) {
                    $candidates[] = $body;
                }
            }
            // A listing of a duplicate already merged into this product is not "linked to another product".
            $linkedElsewhere = array_values(array_filter($linked, static fn (string $id): bool => ($owners[$id] ?? 0) !== $productId && ($mergedInto[$owners[$id] ?? 0] ?? null) !== $productId));
            $target = MercadoLivrePricingAutomation::relinkTarget($closed, $candidates, $linkedElsewhere);
            $row = [
                'product_id' => $productId, 'closed_item' => $itemId, 'title' => (string) ($closed['title'] ?? ''), 'sku' => $sku, 'user_product' => $up,
                'candidates' => array_map(static fn(array $c): string => $c['id'] . ':' . ($c['status'] ?? '') . (isset($owners[(string) $c['id']]) ? ':product' . $owners[(string) $c['id']] : ''), $candidates),
                'target' => $target,
            ];
            if ($target === null) {
                $summary['not_safe']++;
            } elseif ($dryRun) {
                $summary['would_relink']++;
            } else {
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'id', $target, 'text', 'mercadolivre');
                $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'relinked_from', $itemId . '@' . date('c'), 'text', 'mercadolivre');
                $row['floor'] = $this->refloor($company, $productId, $target);
                $linked[] = $target;
                $summary['relinked']++;
            }
            $summary['results'][] = $row;
        }

        return $summary;
    }

    /**
     * Floor of a relinked product = price of the active listing today (the closed listing price is not the price of
     * the product today). Only products that have a floor.
     */
    private function refloor(People $company, int $productId, string $itemId): ?float
    {
        $price = $this->pricing->livePrice($company, $itemId);
        if ($price === null || $price <= 0) {
            return null;
        }
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ? AND price_floor IS NOT NULL',
            [number_format($price, 2, '.', ''), date('Y-m-d H:i:s'), $productId]
        );

        return $price;
    }

    /** Re-floors the products relinked before (extra data relinked_from) with the price of their listing today. */
    /** @param array<int, float> $prices explicit floor per product (e.g. the listing price before the first push) */
    public function refloorRelinked(People $company, bool $dryRun = true, array $prices = []): array
    {
        $out = ['products' => 0, 'dry_run' => $dryRun, 'results' => []];
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id, p.price_floor FROM extra_data de INNER JOIN extra_fields ef ON ef.id = de.extra_fields_id
               INNER JOIN product p ON p.id = de.entity_id
              WHERE ef.context = ? AND ef.field_name = 'relinked_from' AND de.entity_name = 'Product' AND de.data_value <> '' AND p.company_id = ?",
            [self::CONTEXT, (int) $company->getId()]
        );
        foreach ($rows as $row) {
            $productId = (int) $row['entity_id'];
            $itemId = $this->pricing->remoteItemId($productId);
            $price = $itemId !== '' ? $this->pricing->livePrice($company, $itemId) : null;
            if (isset($prices[$productId]) && $prices[$productId] > 0) {
                $price = round((float) $prices[$productId], 2);
                if (!$dryRun) {
                    $this->entityManager->getConnection()->executeStatement(
                        'UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ? AND price_floor IS NOT NULL',
                        [number_format($price, 2, '.', ''), date('Y-m-d H:i:s'), $productId]
                    );
                }
            } elseif (!$dryRun && $itemId !== '') {
                $price = $this->refloor($company, $productId, $itemId);
            }
            $out['products']++;
            $out['results'][] = ['product_id' => $productId, 'item_id' => $itemId, 'previous_floor' => $row['price_floor'] !== null ? (float) $row['price_floor'] : null, 'floor' => $price];
        }

        return $out;
    }

    /**
     * Snapshot of the current Mercado Livre price of every listing of the company that sells with auto price on
     * (with or without a range yet): the floor reference and the revert source.
     *
     * @return list<array{product_id: int, item_id: string, price: ?float, status: ?string, automation: ?array}>
     */
    public function snapshot(People $company): array
    {
        $rows = [];
        foreach ($this->autoPriceProducts($company) as $productId) {
            $itemId = $this->pricing->remoteItemId($productId);
            if ($itemId === '') {
                continue;
            }
            $item = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => 'id,price,status']], $company);
            $automation = $this->client->requestApi('GET', '/pricing-automation/items/' . rawurlencode($itemId) . '/automation', [], $company);
            $rule = MercadoLivrePricingAutomation::currentRule(is_array($automation) ? $automation : null);
            $rows[] = [
                'product_id' => $productId,
                'item_id' => $itemId,
                'price' => is_array($item) && is_numeric($item['price'] ?? null) ? round((float) $item['price'], 2) : null,
                'status' => is_array($item) ? ($item['status'] ?? null) : null,
                'automation' => $rule !== null ? ['rule_id' => $rule, 'min_price' => $automation['min_price'] ?? null, 'max_price' => $automation['max_price'] ?? null] : null,
            ];
        }

        return $rows;
    }

    /**
     * Revert from a snapshot: listings that had no automation get it removed and their price back; listings that
     * had one get the old range back.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function restore(People $company, array $rows, bool $dryRun = false): array
    {
        $summary = ['restored' => 0, 'failed' => 0, 'skipped' => 0, 'dry_run' => $dryRun, 'results' => []];
        foreach ($rows as $row) {
            $itemId = trim((string) ($row['item_id'] ?? ''));
            $price = is_numeric($row['price'] ?? null) ? (float) $row['price'] : null;
            if ($itemId === '' || $price === null || $price <= 0) {
                $summary['skipped']++;
                continue;
            }
            $path = '/pricing-automation/items/' . rawurlencode($itemId) . '/automation';
            $old = is_array($row['automation'] ?? null) ? $row['automation'] : null;
            $result = ['item_id' => $itemId, 'price' => $price, 'action' => $old ? 'restore_range' : 'delete_automation_and_price'];
            if ($dryRun) {
                $summary['results'][] = $result;
                continue;
            }
            if ($old) {
                $payload = MercadoLivrePricingAutomation::payload((string) $old['rule_id'], (float) $old['min_price'], (float) $old['max_price']);
                $response = $payload ? $this->client->requestApi('PUT', $path, ['json' => $payload], $company) : null;
            } else {
                $this->client->requestApi('DELETE', $path, [], $company);
                $response = $this->client->requestApi('PUT', '/items/' . rawurlencode($itemId), ['json' => ['price' => $price]], $company);
            }
            $ok = is_array($response) && !($response['_request_failed'] ?? false);
            $summary[$ok ? 'restored' : 'failed']++;
            $summary['results'][] = $result + ['ok' => $ok];
        }

        return $summary;
    }

    /** Products with a stock selling on Mercado Livre (ML showcase or Full) and auto price on. @return list<int> */
    private function autoPriceProducts(People $company): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT pi.product_id
               FROM product_inventory pi
               INNER JOIN product p ON p.id = pi.product_id
               INNER JOIN inventory i ON i.id = pi.inventory_id
              WHERE p.company_id = ? AND p.active = 1 AND pi.auto_manage_price = 1
                AND (i.type = 'fulfillment' OR EXISTS (
                      SELECT 1 FROM product_showcase_inventory psi INNER JOIN product_showcase ps ON ps.id = psi.product_showcase_id
                      WHERE psi.inventory_id = i.id AND ps.integration_key = 'mercadolivre'))
              ORDER BY pi.product_id",
            [(int) $company->getId()]
        ));
    }
}
