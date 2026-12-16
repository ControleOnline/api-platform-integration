<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Real product cost from the purchases made by the Mercado Livre account of the company as a BUYER
 * (api-platform-integration#280), e.g. stock bought on Mercado Livre itself.
 *
 * - GET /orders/search?buyer=<user id> (paid orders of the last N months, ML keeps 12 months);
 * - each bought listing is matched to the listing of an ERP product: same catalog_product_id or same GTIN = high
 *   confidence (applied); similar title only = review list (never applied);
 * - unit cost = (unit price × quantity + order shipping split by line value) / quantity of the MOST RECENT purchase
 *   of the product;
 * - written as a REAL cost (product.cost_price, cost_estimated = 0, cost_source = "compra ML #<order>"), backup JSON
 *   first, one transaction, revert with restore(). Real costs from other sources (supplier, CSV, purchase order) are
 *   never overwritten: only products without cost, with an estimated cost or with a previous "compra ML" cost.
 * - the price floor keeps working (the floor only depends on the listing price); the auto management recalculates
 *   margin and minimum with the new cost.
 */
class MercadoLivrePurchaseCostService
{
    public const ENABLED_CONFIG = 'mercado-livre-purchases-cost';
    public const SOURCE_PREFIX = 'compra ML #';
    private const CONTEXT = 'MercadoLivre';
    private const ITEM_ATTRIBUTES = 'id,title,catalog_product_id,attributes,variations,status';

    /** @var array<string, ?array> */
    private array $items = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ConfigService $configService,
        // Injected so its constructor installs the token refresher on the shared client.
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    public function listConnectedProviders(): array
    {
        return $this->mercadoLivreService->listConnectedProviders();
    }

    public function enabled(People $company): bool
    {
        return in_array(strtolower(trim((string) ($this->configService->getConfig($company, self::ENABLED_CONFIG) ?? ''), "\" ")), ['1', 'true', 'yes', 'sim'], true);
    }

    /** Paid purchases of the account as buyer, one row per order line. */
    public function purchases(People $company, int $months = 12): array
    {
        $buyerId = trim((string) ($this->configService->getConfig($company, 'mercado-livre-user-id') ?? ''), "\" \n");
        if ($buyerId === '') {
            throw new \RuntimeException('mercadolivre_not_connected');
        }
        $from = (new \DateTimeImmutable('-' . max(1, min(24, $months)) . ' months'))->format('Y-m-d\T00:00:00.000-03:00');
        $rows = [];
        $offset = 0;
        do {
            $page = $this->client->requestApi('GET', '/orders/search', ['query' => [
                'buyer' => $buyerId, 'order.date_created.from' => $from, 'sort' => 'date_desc', 'limit' => 50, 'offset' => $offset,
            ]], $company);
            if (!is_array($page)) {
                throw new \RuntimeException('orders_search_failed');
            }
            $results = (array) ($page['results'] ?? []);
            foreach ($results as $order) {
                if (!is_array($order) || !in_array($order['status'] ?? '', ['paid', 'partially_refunded'], true)) {
                    continue;
                }
                if ((string) ($order['seller']['id'] ?? '') === $buyerId) {
                    continue;
                }
                $shipping = 0.0;
                foreach ((array) ($order['payments'] ?? []) as $payment) {
                    if (is_array($payment) && ($payment['status'] ?? '') === 'approved') {
                        $shipping += (float) ($payment['shipping_cost'] ?? 0);
                    }
                }
                $lines = [];
                foreach ((array) ($order['order_items'] ?? []) as $line) {
                    $lines[] = ['unit_price' => (float) ($line['unit_price'] ?? 0), 'quantity' => (float) ($line['quantity'] ?? 0)];
                }
                foreach ((array) ($order['order_items'] ?? []) as $line) {
                    $item = (array) ($line['item'] ?? []);
                    $variation = [];
                    foreach ((array) ($item['variation_attributes'] ?? []) as $attribute) {
                        $variation[] = ($attribute['name'] ?? '') . ': ' . ($attribute['value_name'] ?? '');
                    }
                    $rows[] = [
                        'order_id' => (string) ($order['id'] ?? ''),
                        'date' => (string) ($order['date_created'] ?? ''),
                        'seller_id' => (string) ($order['seller']['id'] ?? ''),
                        'item_id' => (string) ($item['id'] ?? ''),
                        'title' => (string) ($item['title'] ?? ''),
                        'variation' => implode(', ', $variation),
                        'quantity' => (float) ($line['quantity'] ?? 0),
                        'unit_price' => (float) ($line['unit_price'] ?? 0),
                        'order_shipping' => round($shipping, 2),
                        'unit_cost' => MercadoLivrePurchaseMatcher::unitCost((float) ($line['unit_price'] ?? 0), (float) ($line['quantity'] ?? 0), $shipping, $lines),
                    ];
                }
            }
            $offset += 50;
            $total = (int) ($page['paging']['total'] ?? 0);
        } while ($results !== [] && $offset < $total && $offset < 2000);

        return $rows;
    }

    /**
     * Matches + plan. Nothing is written.
     *
     * @return array{purchases: int, matched: list<array>, review: list<array>, unmatched: int, plan: list<array>}
     */
    public function plan(People $company, int $months = 12): array
    {
        $purchases = $this->purchases($company, $months);
        $listings = $this->erpListings($company);
        $own = [];
        foreach ($listings as $listing) {
            $body = $this->item($company, $listing['item_id']);
            if ($body !== null) {
                $own[] = $listing + ['body' => $body];
            }
        }

        $matched = [];
        $review = [];
        $unmatched = 0;
        foreach ($purchases as $purchase) {
            $bought = $this->item($company, $purchase['item_id']) ?? ['id' => $purchase['item_id'], 'title' => $purchase['title']];
            $bought['title'] = (string) ($bought['title'] ?? $purchase['title']);
            $best = null;
            $autos = [];
            foreach ($own as $listing) {
                $m = MercadoLivrePurchaseMatcher::match($bought, $listing['body']);
                if ($m['auto']) {
                    $autos[$listing['product_id']] = $listing + ['match' => $m];
                }
                if ($best === null || $m['score'] > $best['match']['score']) {
                    $best = $listing + ['match' => $m];
                }
            }
            if (count($autos) === 1) {
                $hit = reset($autos);
                $matched[] = $purchase + ['product_id' => $hit['product_id'], 'product' => $hit['product'], 'by' => $hit['match']['by'], 'score' => 1.0];
            } elseif (count($autos) > 1) {
                $review[] = $purchase + ['product_id' => null, 'product' => implode(' | ', array_map(static fn (array $a): string => $a['product_id'] . ' ' . $a['product'], $autos)), 'by' => 'ambiguous', 'score' => 1.0];
            } elseif ($best !== null && $best['match']['score'] >= MercadoLivrePurchaseMatcher::REVIEW_SCORE) {
                $review[] = $purchase + ['product_id' => $best['product_id'], 'product' => $best['product'], 'by' => 'title', 'score' => $best['match']['score']];
            } else {
                $unmatched++;
            }
        }

        // Most recent purchase per product.
        $latest = [];
        foreach ($matched as $row) {
            if ($row['unit_cost'] === null) {
                continue;
            }
            $id = (int) $row['product_id'];
            if (!isset($latest[$id]) || strcmp($row['date'], $latest[$id]['date']) > 0) {
                $latest[$id] = $row;
            }
        }
        $current = $this->currentCosts(array_keys($latest));
        $plan = [];
        foreach ($latest as $id => $row) {
            $now = $current[$id] ?? ['cost_price' => null, 'cost_estimated' => 1, 'cost_source' => null];
            $source = (string) ($now['cost_source'] ?? '');
            $overwritable = $now['cost_price'] === null || (int) $now['cost_estimated'] === 1 || str_starts_with($source, self::SOURCE_PREFIX);
            $newSource = self::SOURCE_PREFIX . $row['order_id'];
            $action = !$overwritable ? 'keep_real' : (($source === $newSource && abs((float) $now['cost_price'] - $row['unit_cost']) < 0.00005) ? 'unchanged' : 'set');
            $plan[] = [
                'product_id' => $id, 'product' => $row['product'], 'order_id' => $row['order_id'], 'date' => substr($row['date'], 0, 10), 'by' => $row['by'],
                'quantity' => $row['quantity'], 'unit_price' => $row['unit_price'], 'order_shipping' => $row['order_shipping'],
                'previous_cost' => $now['cost_price'] !== null ? (float) $now['cost_price'] : null, 'previous_estimated' => (bool) $now['cost_estimated'],
                'previous_source' => $source, 'cost' => $row['unit_cost'], 'source' => $newSource, 'action' => $action,
            ];
        }

        return ['purchases' => count($purchases), 'matched' => $matched, 'review' => $review, 'unmatched' => $unmatched, 'plan' => $plan];
    }

    /** Applies the plan rows with action "set". Backup first. */
    public function apply(int $companyId, array $plan, string $backupDir): array
    {
        $rows = array_values(array_filter($plan, static fn (array $r): bool => $r['action'] === 'set'));
        if ($rows === []) {
            return ['applied' => 0, 'backup' => null];
        }
        $connection = $this->connection();
        $ids = array_map(static fn (array $r): int => (int) $r['product_id'], $rows);
        $backup = $connection->fetchAllAssociative(
            'SELECT id, cost_price, cost_estimated, cost_source, cost_updated_at FROM product WHERE company_id = :company AND id IN (:ids)',
            ['company' => $companyId, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            throw new \RuntimeException('Não consegui criar a pasta de backup ' . $backupDir);
        }
        $file = sprintf('%s/ml-purchases-cost-%s-c%d-%s.json', rtrim($backupDir, '/'), preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $connection->getDatabase()), $companyId, date('Ymd-His'));
        if (@file_put_contents($file, json_encode(['company' => $companyId, 'created_at' => date('c'), 'rows' => $backup], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('Não consegui gravar o backup ' . $file);
        }
        $this->transactional(static function (Connection $connection) use ($rows, $companyId): void {
            $now = date('Y-m-d H:i:s');
            foreach ($rows as $row) {
                $connection->executeStatement(
                    'UPDATE product SET cost_price = ?, cost_estimated = 0, cost_source = ?, cost_updated_at = ? WHERE id = ? AND company_id = ?',
                    [number_format((float) $row['cost'], 4, '.', ''), mb_substr((string) $row['source'], 0, 40), $now, (int) $row['product_id'], $companyId]
                );
            }
        });

        return ['applied' => count($rows), 'backup' => $file];
    }

    public function restore(string $file, bool $dryRun = false): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data['rows'] ?? null)) {
            throw new \RuntimeException('Backup inválido: ' . $file);
        }
        if (!$dryRun) {
            $this->transactional(static function (Connection $connection) use ($data): void {
                foreach ($data['rows'] as $row) {
                    $connection->executeStatement(
                        'UPDATE product SET cost_price = ?, cost_estimated = ?, cost_source = ?, cost_updated_at = ? WHERE id = ?',
                        [$row['cost_price'], (int) $row['cost_estimated'], $row['cost_source'], $row['cost_updated_at'], (int) $row['id']]
                    );
                }
            });
        }

        return ['restored' => count($data['rows']), 'dry_run' => $dryRun];
    }

    /** @return list<array{product_id: int, product: string, item_id: string}> */
    private function erpListings(People $company): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT p.id AS product_id, p.product, de.data_value AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product'
                AND p.company_id = :company AND p.active = 1 AND de.data_value <> ''
              ORDER BY p.id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId()]
        );

        return array_map(static fn (array $r): array => ['product_id' => (int) $r['product_id'], 'product' => (string) $r['product'], 'item_id' => (string) $r['item_id']], $rows);
    }

    private function item(People $company, string $itemId): ?array
    {
        if ($itemId === '') {
            return null;
        }
        if (!array_key_exists($itemId, $this->items)) {
            $body = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), ['query' => ['attributes' => self::ITEM_ATTRIBUTES, 'include_attributes' => 'all']], $company);
            $this->items[$itemId] = is_array($body) && isset($body['id']) ? $body : null;
        }

        return $this->items[$itemId];
    }

    /** @return array<int, array{cost_price: ?string, cost_estimated: int, cost_source: ?string}> */
    private function currentCosts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id, cost_price, cost_estimated, cost_source FROM product WHERE id IN (:ids)',
            ['ids' => array_map('intval', $ids)],
            ['ids' => ArrayParameterType::INTEGER]
        ) as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    private function transactional(callable $fn): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $fn($connection);
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
