<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Competition of the Mercado Livre catalog listings ("Perdendo para concorrência"), api-platform-integration#413.
 *
 * Reads, from the official API, the price to win of each listing (GET /items/{id}/price_to_win) and the offers of the
 * other sellers of its catalog product (GET /products/{id}/items), keeps the last reading per listing and reports
 * how many listings are losing. It never changes a price: adjusting is a separate, human-approved step.
 *
 * Failure rules: a listing outside the catalog or without price_to_win is "no_data" (never "winning"); a transport,
 * token or rate-limit failure is an error and the previous reading is kept untouched. A 429 stops the sync.
 */
class MercadoLivreCompetitionService
{
    /** Pause between listings of a sync, well below the Mercado Livre request limits. */
    private const PAUSE_MICROSECONDS = 250000;
    private const DEFAULT_LIMIT = 100;
    private const MAX_LIMIT = 500;
    /** HTTP statuses where Mercado Livre says the listing has no price to win (not in catalog / not eligible). */
    private const NO_DATA_HTTP = [400, 404, 409, 422];

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly MercadoLivreCompetitionStore $store,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Live reading of one listing, optionally with the catalog offers; saved when the listing is linked to a product.
     *
     * @return array<string, mixed>
     */
    public function readItem(People $provider, string $itemId, bool $withOffers = false, bool $persist = true, ?int $productId = null): array
    {
        $itemId = strtoupper(trim($itemId));
        if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
            return ['success' => false, 'error' => 'invalid_item_id', 'message' => 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.'];
        }

        $body = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId) . '/price_to_win', [
            'query' => ['siteId' => substr($itemId, 0, 3), 'version' => 'v2'],
        ], $provider);

        $noDataReason = null;
        if ($body === null) {
            $error = $this->client->getLastError();
            $status = (int) ($error['status'] ?? 0);
            if (!in_array($status, self::NO_DATA_HTTP, true)) {
                $this->logger?->warning('Mercado Livre price_to_win failed', ['item_id' => $itemId, 'http_status' => $status]);

                return ['item_id' => $itemId] + MercadoLivreListingService::sanitizeError($status, is_array($error['body'] ?? null) ? $error['body'] : [], 'get_price_to_win');
            }
            $noDataReason = 'not_in_catalog';
        }

        $result = MercadoLivrePriceToWin::normalize($body, $itemId, null, $noDataReason);
        $result['read_at'] = date('c');
        $result['success'] = true;
        $result['catalog_product_id'] = null;

        if ($withOffers) {
            $item = $this->client->getItem($itemId, $provider);
            if (is_array($item)) {
                $result['catalog_product_id'] = isset($item['catalog_product_id']) && $item['catalog_product_id'] !== '' ? (string) $item['catalog_product_id'] : null;
                if ($result['our_price'] === null && is_numeric($item['price'] ?? null) && (float) $item['price'] > 0) {
                    $result['our_price'] = round((float) $item['price'], 2);
                }
            }
        }

        if ($withOffers) {
            $result['catalog_offers'] = $this->catalogOffers($provider, $result['catalog_product_id'], $itemId);
        }

        if ($persist) {
            $productId ??= $this->productIdOf($provider, $itemId);
            if ($productId !== null) {
                $result = $this->remember($productId, $result);
            }
        }

        return $result;
    }

    /**
     * Reads the linked listings of the company (oldest reading first) and stores them. Stops on rate limit/deadline.
     *
     * @return array<string, mixed>
     */
    public function syncCompany(People $company, int $limit = self::DEFAULT_LIMIT, ?int $deadline = null, bool $pause = true): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $deadline ??= time() + 240;
        $summary = ['success' => true, 'read' => 0, 'failed' => 0, 'started_losing' => [], 'stopped' => null, 'errors' => []];

        $listings = $this->store->linkedListings($company);
        $stored = [];
        foreach ($listings as $listing) {
            $stored[$listing['item_id']] = $this->store->find($listing['product_id']);
        }
        usort($listings, static fn (array $a, array $b): int => strcmp((string) ($stored[$a['item_id']]['read_at'] ?? ''), (string) ($stored[$b['item_id']]['read_at'] ?? '')));

        foreach (array_slice($listings, 0, $limit) as $listing) {
            if (time() >= $deadline) {
                $summary['stopped'] = 'deadline';
                break;
            }
            $result = $this->readItem($company, $listing['item_id'], false, true, $listing['product_id']);
            if (empty($result['success'])) {
                $summary['failed']++;
                $summary['errors'][] = ['item_id' => $listing['item_id'], 'error' => $result['error'] ?? 'error', 'http_status' => $result['http_status'] ?? null];
                if (($result['http_status'] ?? 0) === 429) {
                    $summary['stopped'] = 'rate_limited';
                    break;
                }
                if (in_array($result['http_status'] ?? 0, [401, 403], true)) {
                    $summary['stopped'] = 'unauthorized';
                    break;
                }
                continue;
            }
            $summary['read']++;
            if (!empty($result['started_losing'])) {
                $summary['started_losing'][] = $listing['item_id'];
            }
            if ($pause) {
                usleep(self::PAUSE_MICROSECONDS);
            }
        }
        $summary['errors'] = array_slice($summary['errors'], 0, 20);
        $summary['pending'] = max(0, count($listings) - $summary['read'] - $summary['failed']);

        return $summary;
    }

    /**
     * Report from the stored readings: counts per status and the rows, losing first by the biggest gap to win.
     * A listing never read is "no_data". $status filters (competing | sharing_first_place | winning | no_data).
     *
     * @return array<string, mixed>
     */
    public function report(People $company, ?string $status = null): array
    {
        $items = [];
        $lastRead = null;
        foreach ($this->store->rows($company) as $row) {
            $snapshot = is_array($row['snapshot']) ? $row['snapshot'] : MercadoLivrePriceToWin::normalize(null, $row['item_id'], null, 'never_read') + ['read_at' => null];
            $items[] = [
                'product_id' => $row['product_id'],
                'product' => $row['product'],
                'sku' => $row['sku'],
                'minimum_price' => $row['minimum_price'],
            ] + $snapshot;
            if (($snapshot['read_at'] ?? null) !== null && ($lastRead === null || $snapshot['read_at'] > $lastRead)) {
                $lastRead = $snapshot['read_at'];
            }
        }

        $summary = MercadoLivrePriceToWin::summarize($items);
        $items = MercadoLivrePriceToWin::sortForReport($items);
        $status = $status !== null ? strtolower(trim($status)) : null;
        if ($status !== null && $status !== '' && $status !== 'all') {
            // "losing" is the friendly alias of the Mercado Livre status "competing".
            $status = $status === 'losing' ? MercadoLivrePriceToWin::COMPETING : $status;
            $items = array_values(array_filter($items, static fn (array $item): bool => ($item['status'] ?? null) === $status));
        }

        return ['success' => true, 'summary' => $summary, 'last_read_at' => $lastRead, 'count' => count($items), 'items' => $items];
    }

    /** @return array{offers: list<array<string, mixed>>, total: int, our_position: ?int, cheapest_price: ?float}|array<string, mixed> */
    private function catalogOffers(People $provider, ?string $catalogProductId, string $itemId): array
    {
        if ($catalogProductId === null) {
            return ['available' => false, 'reason' => 'item_without_catalog_product', 'offers' => [], 'total' => 0, 'our_position' => null, 'cheapest_price' => null];
        }
        $body = $this->client->requestApi('GET', '/products/' . rawurlencode($catalogProductId) . '/items', ['query' => ['limit' => 50]], $provider);
        if ($body === null) {
            $error = $this->client->getLastError();

            return ['available' => false, 'reason' => 'offers_unavailable', 'http_status' => (int) ($error['status'] ?? 0), 'offers' => [], 'total' => 0, 'our_position' => null, 'cheapest_price' => null];
        }

        return ['available' => true, 'catalog_product_id' => $catalogProductId] + MercadoLivrePriceToWin::offers($body, $itemId);
    }

    /**
     * Saves the reading and keeps when the status changed and since when the listing is losing.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed> the result with the change fields
     */
    private function remember(int $productId, array $result): array
    {
        $previous = $this->store->find($productId);
        $changed = ($previous['status'] ?? null) !== $result['status'];
        $result['previous_status'] = $changed ? ($previous['status'] ?? null) : ($previous['previous_status'] ?? null);
        $result['status_changed_at'] = $changed ? $result['read_at'] : ($previous['status_changed_at'] ?? $result['read_at']);
        $result['losing_since'] = $result['status'] === MercadoLivrePriceToWin::COMPETING
            ? ($previous['status'] ?? null) === MercadoLivrePriceToWin::COMPETING ? ($previous['losing_since'] ?? $result['read_at']) : $result['read_at']
            : null;
        $result['started_losing'] = MercadoLivrePriceToWin::startedLosing($previous, $result);

        $snapshot = $result;
        unset($snapshot['success'], $snapshot['catalog_offers'], $snapshot['started_losing']);
        $this->store->save($productId, $snapshot);

        return $result;
    }

    private function productIdOf(People $provider, string $itemId): ?int
    {
        foreach ($this->store->linkedListings($provider) as $listing) {
            if ($listing['item_id'] === $itemId) {
                return $listing['product_id'];
            }
        }

        return null;
    }
}
