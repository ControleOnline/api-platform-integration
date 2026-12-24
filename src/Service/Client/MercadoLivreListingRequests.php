<?php

namespace ControleOnline\Service\Client;

use ControleOnline\Entity\People;

/**
 * Listing endpoints: stock, status, category attributes, create/validate/update,
 * description, clips and SKU lookup.
 * Composed by MercadoLivreClient (api-platform-mcp#230), which provides
 * requestApi(), sendWithRefresh() and requestMultipart().
 */
trait MercadoLivreListingRequests
{
    /**
     * Updates listing available_quantity on Mercado Livre.
     * @see https://developers.mercadolivre.com.br/pt_br/estoque
     */
    public function updateItemAvailableQuantity(string $itemId, int $availableQuantity, ?People $provider = null): ?array
    {
        $itemId = trim($itemId);
        if ($itemId === '') {
            return null;
        }
        if ($availableQuantity < 0) {
            return null;
        }

        return $this->requestApi('PUT', '/items/' . rawurlencode($itemId), [
            'json' => [
                'available_quantity' => $availableQuantity,
            ],
        ], $provider);
    }

    /** Pauses, reactivates or closes a listing ("paused", "active" or "closed"; closed is permanent). */
    public function updateItemStatus(string $itemId, string $status, ?People $provider = null): ?array
    {
        $itemId = trim($itemId);
        if ($itemId === '' || !in_array($status, ['paused', 'active', 'closed'], true)) {
            return null;
        }

        return $this->requestApi('PUT', '/items/' . rawurlencode($itemId), [
            'json' => [
                'status' => $status,
            ],
        ], $provider);
    }

    /** GET /categories/{id}/attributes (required/optional attributes, allowed values). */
    public function getCategoryAttributes(string $categoryId, ?People $provider = null): ?array
    {
        return $this->requestApi('GET', '/categories/' . rawurlencode($categoryId) . '/attributes', [], $provider);
    }

    /**
     * POST /items. Returns status + body so callers can report Mercado Livre
     * validation causes (201 + item on success).
     *
     * @param array<string, mixed> $item
     * @return array{status: int, body: array}
     */
    public function createItem(array $item, ?People $provider = null): array
    {
        return $this->sendWithRefresh('POST', '/items', ['json' => $item], $provider);
    }

    /**
     * POST /items/validate: validates a payload without publishing
     * (204 when valid, 400 with cause list otherwise).
     *
     * @param array<string, mixed> $item
     * @return array{status: int, body: array}
     */
    public function validateItem(array $item, ?People $provider = null): array
    {
        return $this->sendWithRefresh('POST', '/items/validate', ['json' => $item], $provider);
    }

    /**
     * PUT /items/{id} with only the given fields.
     *
     * @param array<string, mixed> $fields
     * @return array{status: int, body: array}
     */
    public function updateItem(string $itemId, array $fields, ?People $provider = null): array
    {
        return $this->sendWithRefresh('PUT', '/items/' . rawurlencode(trim($itemId)), ['json' => $fields], $provider);
    }

    /**
     * Replaces the plain-text description: PUT /items/{id}/description?api_version=2,
     * falling back to POST /items/{id}/description when the item has none yet.
     *
     * @return array{status: int, body: array}
     */
    public function updateItemDescription(string $itemId, string $plainText, ?People $provider = null): array
    {
        $path = '/items/' . rawurlencode(trim($itemId)) . '/description';
        $result = $this->sendWithRefresh('PUT', $path . '?api_version=2', ['json' => ['plain_text' => $plainText]], $provider);
        if ($result['status'] === 404) {
            $result = $this->sendWithRefresh('POST', $path, ['json' => ['plain_text' => $plainText]], $provider);
        }

        return $result;
    }

    /**
     * Clips of a listing with moderation status per site:
     * GET /marketplace/items/{id}/clips (Working with Clips, documented for
     * Global Selling; local sellers may get 403 PolicyAgent).
     *
     * @return array{status: int, body: array}
     */
    public function getItemClips(string $itemId, ?People $provider = null): array
    {
        return $this->sendWithRefresh('GET', '/marketplace/items/' . rawurlencode(trim($itemId)) . '/clips', [], $provider);
    }

    /**
     * Uploads one clip (short vertical video) to an active listing:
     * POST /marketplace/items/{id}/clips/upload, multipart field "file"
     * plus "site_id" (e.g. MLB). The clip enters Mercado Livre moderation
     * (24-48h) before it shows on the listing.
     *
     * @return array{status: int, body: array}
     */
    public function uploadItemClip(string $itemId, string $filename, string $content, string $contentType, string $siteId, ?People $provider = null): array
    {
        return $this->requestMultipart(
            '/marketplace/items/' . rawurlencode(trim($itemId)) . '/clips/upload',
            'file',
            $filename,
            $content,
            $contentType,
            $provider,
            ['site_id' => $siteId]
        );
    }

    /**
     * Seller items carrying this SKU, either in the SELLER_SKU attribute
     * (seller_sku) or in seller_custom_field (sku). Null when the search failed.
     *
     * @return list<string>|null
     */
    public function findSellerItemIdsBySku(string $userId, string $sku, ?People $provider = null): ?array
    {
        $ids = [];
        foreach (['seller_sku', 'sku'] as $param) {
            $result = $this->requestApi('GET', '/users/' . rawurlencode($userId) . '/items/search', [
                'query' => [$param => $sku],
            ], $provider);
            if (!is_array($result)) {
                return null;
            }
            foreach ((array) ($result['results'] ?? []) as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }
}
