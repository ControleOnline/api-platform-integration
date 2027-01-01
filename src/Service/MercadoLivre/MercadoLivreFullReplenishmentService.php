<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the Mercado Livre Full replenishment planning (official doc "Planejamento de reposição para
 * Fulfilment": GET /marketplace/fbm/sellers/{seller_id}/user-products/replenishment) and stores, on the
 * product_inventory row of the company's Full warehouse, the suggested quantity and the stock the channel
 * reports (api-platform-integration#167, rule of #144). The ERP then sends min(suggestion × X%, cap) and
 * keeps the Full out of the own stock (api-platform-products#27).
 *
 * Listings are matched by seller SKU (= product SKU) or by the user product id cached from /items/{id}.
 */
class MercadoLivreFullReplenishmentService
{
    private const CONTEXT = 'MercadoLivre';
    private const USER_ID_CONFIG = 'mercado-livre-user-id';
    private const ACCESS_TOKEN_CONFIG = 'mercado-livre-access-token';
    private const PAGE_SIZE = 20;
    private const MAX_PAGES = 50;
    private const ITEM_LOOKUPS_PER_RUN = 100;
    public const FULL_INVENTORY_NAME = 'Full Mercado Livre';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ExtraDataService $extraDataService,
        private readonly ConfigService $configService,
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    /** @return list<People> */
    public function connectedProviders(): array
    {
        return $this->mercadoLivreService->listConnectedProviders();
    }

    public function sync(People $company, string $country = 'BR'): array
    {
        $sellerId = trim((string) ($this->configService->getConfig($company, self::USER_ID_CONFIG) ?? ''));
        if ($sellerId === '' || trim((string) ($this->configService->getConfig($company, self::ACCESS_TOKEN_CONFIG) ?? '')) === '') {
            return ['success' => false, 'error' => 'not_connected'];
        }

        $bySku = $this->productsBySku($company);
        $byUserProduct = $this->productsByUserProduct($company);
        $fullInventoryId = null;
        $summary = ['success' => true, 'results' => 0, 'stored' => 0, 'unmatched' => 0, 'pages' => 0];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->client->requestApi('GET', sprintf(
                '/marketplace/fbm/sellers/%s/user-products/replenishment?country=%s&limit=%d&offset=%d',
                rawurlencode($sellerId),
                rawurlencode($country),
                self::PAGE_SIZE,
                $page * self::PAGE_SIZE
            ), [], $company);
            if (!is_array($response)) {
                $summary['success'] = $page > 0;
                $summary['error'] = 'api_error';
                break;
            }
            $summary['pages']++;
            $results = is_array($response['results'] ?? null) ? $response['results'] : [];

            foreach ($results as $result) {
                $summary['results']++;
                $identifiers = is_array($result['identifiers'] ?? null) ? $result['identifiers'] : [];
                $productId = $byUserProduct[(string) ($identifiers['user_product_id'] ?? '')]
                    ?? $bySku[strtolower(trim((string) ($identifiers['seller_sku'] ?? '')))]
                    ?? null;
                if ($productId === null || empty($identifiers['inventory_id'])) {
                    $summary['unmatched']++;
                    continue;
                }

                $fullInventoryId ??= $this->fullInventoryId($company);
                $stock = is_array($result['stock'] ?? null) && isset($result['stock']['total_stock']) ? (float) $result['stock']['total_stock'] : null;
                $this->store($fullInventoryId, $productId, MercadoLivrePricingAutomation::suggestedQuantity($result), $stock);
                $summary['stored']++;
            }

            $total = (int) ($response['paging']['total'] ?? 0);
            if ($results === [] || ($page + 1) * self::PAGE_SIZE >= $total) {
                break;
            }
        }

        return $summary;
    }

    /** @return array<string, int> lower-cased SKU => product id */
    private function productsBySku(People $company): array
    {
        $map = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT id, sku FROM product WHERE company_id = ? AND sku IS NOT NULL AND sku <> ''",
            [(int) $company->getId()]
        ) as $row) {
            $map[strtolower(trim((string) $row['sku']))] = (int) $row['id'];
        }

        return $map;
    }

    /**
     * user_product_id => product id, from the extra data; listings still without it are looked up on
     * /items/{id} (a few per run) and cached.
     *
     * @return array<string, int>
     */
    private function productsByUserProduct(People $company): array
    {
        $map = [];
        $lookups = 0;
        foreach ($this->connection()->fetchFirstColumn(
            'SELECT id FROM product WHERE company_id = ? AND active = 1',
            [(int) $company->getId()]
        ) as $productId) {
            $productId = (int) $productId;
            $userProduct = trim((string) ($this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, 'user_product_id') ?? ''));
            if ($userProduct === '') {
                $itemId = trim((string) ($this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, 'id') ?? ''));
                if ($itemId === '' || $lookups >= self::ITEM_LOOKUPS_PER_RUN) {
                    continue;
                }
                $lookups++;
                $item = $this->client->getItem($itemId, $company);
                $userProduct = is_array($item) ? trim((string) ($item['user_product_id'] ?? '')) : '';
                if ($userProduct !== '') {
                    $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'user_product_id', $userProduct, 'text', 'mercadolivre');
                    if (!empty($item['inventory_id'])) {
                        $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'inventory_id', (string) $item['inventory_id'], 'text', 'mercadolivre');
                    }
                }
            }
            if ($userProduct !== '') {
                $map[$userProduct] = $productId;
            }
        }
        $store = new MercadoLivreListingStore($this->entityManager);
        foreach ($store->listings((int) $company->getId()) as $listing) {
            $userProduct = trim((string) ($listing['data']['user_product_id'] ?? ''));
            if ($userProduct === '' && $lookups < self::ITEM_LOOKUPS_PER_RUN) {
                $lookups++;
                $item = $this->client->getItem($listing['item_id'], $company);
                $userProduct = is_array($item) ? trim((string) ($item['user_product_id'] ?? '')) : '';
                if ($userProduct !== '') {
                    $store->update($listing['product_id'], $listing['item_id'], ['user_product_id' => $userProduct]
                        + (empty($item['inventory_id']) ? [] : ['inventory_id' => (string) $item['inventory_id']]));
                }
            }
            if ($userProduct !== '') {
                $map[$userProduct] ??= $listing['product_id'];
            }
        }

        return $map;
    }

    /**
     * What the ERP holds today for the Full warehouse (restock suggestion and the stock the channel reports), by product id.
     * Read-only: used to answer before/after of the manual sync (api-platform-integration#431).
     *
     * @return array<int, array{restock_suggestion: ?int, external_stock: ?float}>
     */
    public function snapshot(People $company): array
    {
        $inventoryId = $this->findFullInventoryId($company);
        if ($inventoryId === null) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT product_id, restock_suggestion, external_stock FROM product_inventory WHERE inventory_id = ?',
            [$inventoryId]
        ) as $row) {
            $out[(int) $row['product_id']] = [
                'restock_suggestion' => $row['restock_suggestion'] === null ? null : (int) $row['restock_suggestion'],
                'external_stock' => $row['external_stock'] === null ? null : (float) $row['external_stock'],
            ];
        }

        return $out;
    }

    private function findFullInventoryId(People $company): ?int
    {
        foreach ($this->connection()->fetchAllAssociative('SELECT id, inventory, type FROM inventory WHERE people_id = ? ORDER BY id', [(int) $company->getId()]) as $row) {
            if ($row['type'] === 'fulfillment' || preg_match('/(^|[^a-z])full([^a-z]|$)/i', (string) $row['inventory']) === 1) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /** The company's Full warehouse (inventory.type = fulfillment, or named "full"); created when missing. */
    public function fullInventoryId(People $company): int
    {
        $found = $this->findFullInventoryId($company);
        if ($found !== null) {
            return $found;
        }
        $connection = $this->connection();
        $connection->executeStatement(
            "INSERT INTO inventory (inventory, type, people_id) VALUES (?, 'fulfillment', ?)",
            [self::FULL_INVENTORY_NAME, (int) $company->getId()]
        );

        return (int) $connection->lastInsertId();
    }

    private function store(int $inventoryId, int $productId, ?int $suggestion, ?float $stock): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum,
                    restock_suggestion, restock_suggestion_source, restock_suggestion_at, external_stock)
             VALUES (:inventory, :product, 0, 0, 0, 0, 0, 0, :suggestion, 'mercadolivre', NOW(), :stock)
             ON DUPLICATE KEY UPDATE restock_suggestion = VALUES(restock_suggestion),
                    restock_suggestion_source = 'mercadolivre', restock_suggestion_at = NOW(), external_stock = VALUES(external_stock)",
            ['inventory' => $inventoryId, 'product' => $productId, 'suggestion' => $suggestion, 'stock' => $stock]
        );
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
