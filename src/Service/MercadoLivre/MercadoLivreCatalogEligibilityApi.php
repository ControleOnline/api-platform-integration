<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Catalog eligibility of Mercado Livre listings and the opt-in into the catalog, for the API and the MCP tools
 * (api-platform-integration#428, epic #415).
 *
 * Official endpoints (developers.mercadolivre.com.br, "Elegibilidade" and "Publicar no catálogo"):
 * - GET  /items/{id}/catalog_listing_eligibility           one listing;
 * - GET  /multiget/catalog_listing_eligibility?ids=a,b     several listings in one request;
 * - POST /items/catalog_listings {item_id, catalog_product_id, variation_id?}   opt-in of a traditional listing.
 *
 * Reading changes nothing. The opt-in creates a catalog listing, so it only runs when the eligibility read right
 * before says READY_FOR_OPTIN, reads again after, and logs before/request/after (no tokens). The catalog product
 * must be given by the caller: the seller confirms that its datasheet matches the product being sold.
 */
final class MercadoLivreCatalogEligibilityApi
{
    public const MAX_IDS = 20;

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Eligibility of one or more listings (up to MAX_IDS). Failures of one listing do not hide the others.
     *
     * @param list<string> $itemIds
     * @return array<string, mixed>
     */
    public function read(People $provider, array $itemIds): array
    {
        $ids = [];
        foreach ($itemIds as $itemId) {
            $itemId = strtoupper(trim((string) $itemId));
            if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
                return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
            }
            $ids[$itemId] = $itemId;
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return self::invalid('invalid_item_id', 'Informe ao menos um item_id.');
        }
        if (count($ids) > self::MAX_IDS) {
            return self::invalid('too_many_items', 'Informe no máximo ' . self::MAX_IDS . ' anúncios por consulta.');
        }

        if (count($ids) === 1) {
            $one = $this->readOne($provider, $ids[0]);
            if (isset($one['error'])) {
                return $one;
            }

            return ['success' => true, 'items' => [$one], 'errors' => []] + self::counts([$one]);
        }

        $body = $this->client->requestApi('GET', '/multiget/catalog_listing_eligibility', ['query' => ['ids' => implode(',', $ids)]], $provider);
        if ($body === null) {
            return $this->failure('get_catalog_eligibility');
        }

        $items = [];
        $errors = [];
        $seen = [];
        foreach ($body as $row) {
            // Multiget may wrap each answer as {code, body}; accept both shapes.
            $row = is_array($row) && isset($row['body']) && is_array($row['body']) ? $row['body'] + ['_code' => $row['code'] ?? null] : $row;
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $id = strtoupper((string) $row['id']);
            $seen[$id] = true;
            if (isset($row['_code']) && (int) $row['_code'] >= 400) {
                $errors[] = ['item_id' => $id, 'http_status' => (int) $row['_code']];
                continue;
            }
            $items[] = MercadoLivreCatalogEligibility::normalize($row, $id);
        }
        foreach ($ids as $id) {
            if (!isset($seen[$id])) {
                $errors[] = ['item_id' => $id, 'error' => 'no_answer'];
            }
        }

        return ['success' => true, 'items' => $items, 'errors' => $errors] + self::counts($items);
    }

    /**
     * Opt-in of a traditional listing (or of one of its variations) into the catalog product given.
     *
     * @return array<string, mixed>
     */
    public function optIn(People $provider, string $itemId, string $catalogProductId, ?int $variationId = null): array
    {
        $itemId = strtoupper(trim($itemId));
        $catalogProductId = strtoupper(trim($catalogProductId));
        if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }
        if (!MercadoLivrePricingAutomationApi::validItemId($catalogProductId)) {
            return self::invalid('invalid_catalog_product_id', 'catalog_product_id deve ser o id do produto de catálogo, por exemplo MLB12345678.');
        }
        if ($variationId !== null && $variationId <= 0) {
            return self::invalid('invalid_variation_id', 'variation_id deve ser um número maior que zero.');
        }

        $before = $this->readOne($provider, $itemId);
        if (isset($before['error'])) {
            return $before;
        }
        $check = MercadoLivreCatalogEligibility::canOptIn($before, $variationId);
        $request = array_filter(['item_id' => $itemId, 'catalog_product_id' => $catalogProductId, 'variation_id' => $variationId], static fn (mixed $v): bool => $v !== null);
        if (!$check['ok']) {
            $this->log('refused', $provider, $itemId, $before, $request, null, null, $check['error']);

            return ['success' => false, 'item_id' => $itemId, 'changed' => false, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before];
        }

        $created = $this->client->requestApi('POST', '/items/catalog_listings', ['json' => $request], $provider);
        if ($created === null) {
            $error = $this->client->getLastError();
            $status = (int) ($error['status'] ?? 0);
            $this->log('failed', $provider, $itemId, $before, $request, null, $status);

            return ['item_id' => $itemId, 'changed' => false, 'before' => $before, 'request' => $request]
                + MercadoLivreListingService::sanitizeError($status, is_array($error['body'] ?? null) ? $error['body'] : [], 'catalog_optin');
        }

        $after = $this->readOne($provider, $itemId);
        $afterSummary = isset($after['error']) ? null : $after;
        $newItemId = isset($created['id']) ? strtoupper((string) $created['id']) : null;
        $this->log('changed', $provider, $itemId, $before, $request, $afterSummary, null, null, $newItemId);

        return [
            'success' => true,
            'item_id' => $itemId,
            'changed' => true,
            'catalog_item_id' => $newItemId,
            'catalog_listing' => is_bool($created['catalog_listing'] ?? null) ? $created['catalog_listing'] : null,
            'before' => $before,
            'after' => $afterSummary,
        ];
    }

    /** @return array<string, mixed> normalized eligibility, or an error array */
    private function readOne(People $provider, string $itemId): array
    {
        $body = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId) . '/catalog_listing_eligibility', [], $provider);
        if ($body === null) {
            return ['item_id' => $itemId] + $this->failure('get_catalog_eligibility');
        }

        return MercadoLivreCatalogEligibility::normalize($body, $itemId);
    }

    /** @return array<string, mixed> */
    private function failure(string $operation): array
    {
        $error = $this->client->getLastError();
        $status = (int) ($error['status'] ?? 0);
        $this->logger?->warning('Mercado Livre catalog eligibility failed', ['operation' => $operation, 'http_status' => $status]);

        return MercadoLivreListingService::sanitizeError($status, is_array($error['body'] ?? null) ? $error['body'] : [], $operation);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{summary: array<string, int>}
     */
    private static function counts(array $items): array
    {
        $summary = ['total' => count($items), 'eligible_for_optin' => 0];
        foreach ($items as $item) {
            $summary[$item['status']] = ($summary[$item['status']] ?? 0) + 1;
            if ($item['eligible_for_optin']) {
                $summary['eligible_for_optin']++;
            }
        }

        return ['summary' => $summary];
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    private function log(string $outcome, People $provider, string $itemId, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null, ?string $newItemId = null): void
    {
        $this->logger?->info('Mercado Livre catalog opt-in ' . $outcome, [
            'company_id' => $provider->getId(),
            'item_id' => $itemId,
            'before' => $before,
            'request' => $request,
            'after' => $after,
            'catalog_item_id' => $newItemId,
            'http_status' => $httpStatus,
            'reason' => $reason,
        ]);
    }
}
