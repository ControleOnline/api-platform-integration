<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;

/**
 * Listing writes for the MCP tools (api-platform-mcp#230), on top of the
 * existing seller connection and MercadoLivreClient.
 *
 * Safety rules:
 * - create never duplicates: the payload must carry a SKU (seller_custom_field
 *   or the SELLER_SKU attribute, also inside variations); when any of those
 *   SKUs is already used by a listing of the seller, creation is refused and
 *   the existing item ids are returned. If the duplicate search itself fails,
 *   creation is refused too (fail closed).
 * - pause_after_create pauses the new listing right away and reports the
 *   final status; a pause failure is reported, never hidden.
 * - Mercado Livre errors are returned sanitized: HTTP status, ML error code,
 *   message and cause codes/messages only (no headers, tokens or raw bodies).
 */
final class MercadoLivreListingService
{
    private const MAX_CAUSES = 20;
    private const MAX_TEXT = 500;

    public function __construct(
        private readonly MercadoLivreClient $client,
    ) {
    }

    public function getCategoryAttributes(People $provider, string $categoryId): array
    {
        $attributes = $this->client->getCategoryAttributes($categoryId, $provider);
        if (!is_array($attributes)) {
            return $this->failureFromLastError('get_category_attributes');
        }

        return ['success' => true, 'category_id' => $categoryId, 'attributes' => $attributes];
    }

    /** @param array<string, mixed> $item */
    public function createItem(People $provider, string $sellerId, array $item, bool $validateOnly, bool $pauseAfterCreate): array
    {
        if ($validateOnly) {
            $result = $this->client->validateItem($item, $provider);
            if ($result['status'] >= 200 && $result['status'] < 300) {
                return ['success' => true, 'validate_only' => true, 'valid' => true, 'published' => false];
            }

            return ['validate_only' => true, 'valid' => false, 'published' => false]
                + self::sanitizeError($result['status'], $result['body'], 'validate_item');
        }

        $skus = self::extractSkus($item);
        if ($skus === []) {
            return [
                'success' => false,
                'error' => 'sku_required',
                'message' => 'Informe o SKU (seller_custom_field ou atributo SELLER_SKU) para permitir a checagem de duplicidade antes de publicar.',
            ];
        }
        if (trim($sellerId) === '') {
            return ['success' => false, 'error' => 'seller_not_configured', 'message' => 'Mercado Livre seller id is not configured'];
        }

        $existing = [];
        foreach ($skus as $sku) {
            $ids = $this->client->findSellerItemIdsBySku($sellerId, $sku, $provider);
            if ($ids === null) {
                return ['published' => false] + $this->failureFromLastError('duplicate_check')
                    + ['message_detail' => 'Não foi possível verificar duplicidade por SKU; nada foi publicado.'];
            }
            foreach ($ids as $id) {
                $existing[$id] = $sku;
            }
        }
        if ($existing !== []) {
            return [
                'success' => false,
                'error' => 'duplicate_sku',
                'published' => false,
                'message' => 'Já existe anúncio deste vendedor com o mesmo SKU; nada foi publicado. Use mercadolivre_update_item no anúncio existente.',
                'existing_items' => array_map(
                    static fn (string $id, string $sku): array => ['item_id' => $id, 'sku' => $sku],
                    array_keys($existing),
                    array_values($existing)
                ),
            ];
        }

        $created = $this->client->createItem($item, $provider);
        if ($created['status'] < 200 || $created['status'] >= 300 || !is_string($created['body']['id'] ?? null)) {
            return ['published' => false] + self::sanitizeError($created['status'], $created['body'], 'create_item');
        }

        $itemId = $created['body']['id'];
        $response = [
            'success' => true,
            'published' => true,
            'item_id' => $itemId,
            'permalink' => $created['body']['permalink'] ?? null,
            'status' => $created['body']['status'] ?? null,
            'paused_after_create' => false,
        ];

        if ($pauseAfterCreate && ($response['status'] ?? null) !== 'paused') {
            $paused = $this->client->updateItemStatus($itemId, 'paused', $provider);
            if (is_array($paused)) {
                $response['status'] = $paused['status'] ?? 'paused';
                $response['paused_after_create'] = true;
            } else {
                $response['warning'] = 'Anúncio criado, mas a pausa automática falhou: pause manualmente com mercadolivre_update_item_status.';
                $response['pause_error'] = $this->failureFromLastError('pause_after_create');
            }
        }

        return $response;
    }

    /** @param array<string, mixed> $fields */
    public function updateItem(People $provider, string $itemId, array $fields): array
    {
        $result = $this->client->updateItem($itemId, $fields, $provider);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            return ['item_id' => $itemId] + self::sanitizeError($result['status'], $result['body'], 'update_item');
        }

        return [
            'success' => true,
            'item_id' => $itemId,
            'updated_fields' => array_keys($fields),
            'item' => self::itemSummary($result['body'], $itemId),
        ];
    }

    public function updateItemDescription(People $provider, string $itemId, string $plainText): array
    {
        $result = $this->client->updateItemDescription($itemId, $plainText, $provider);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            return ['item_id' => $itemId] + self::sanitizeError($result['status'], $result['body'], 'update_item_description');
        }

        return ['success' => true, 'item_id' => $itemId, 'description_length' => mb_strlen($plainText)];
    }

    public function updateItemStatus(People $provider, string $itemId, string $status): array
    {
        if (!in_array($status, ['active', 'paused', 'closed'], true)) {
            return ['success' => false, 'error' => 'invalid_status', 'message' => 'status must be active, paused or closed'];
        }

        $result = $this->client->updateItemStatus($itemId, $status, $provider);
        if (!is_array($result)) {
            return ['item_id' => $itemId] + $this->failureFromLastError('update_item_status');
        }

        return ['success' => true, 'item_id' => $itemId, 'requested_status' => $status, 'status' => $result['status'] ?? $status];
    }

    /**
     * SKUs present in an item payload: seller_custom_field and SELLER_SKU
     * attribute, at item and variation level.
     *
     * @param array<string, mixed> $item
     * @return list<string>
     */
    public static function extractSkus(array $item): array
    {
        $skus = [];
        $collect = static function (array $node) use (&$skus): void {
            $custom = $node['seller_custom_field'] ?? null;
            if (is_string($custom) && trim($custom) !== '') {
                $skus[trim($custom)] = true;
            }
            foreach ((array) ($node['attributes'] ?? []) as $attribute) {
                if (is_array($attribute) && strtoupper((string) ($attribute['id'] ?? '')) === 'SELLER_SKU') {
                    $value = $attribute['value_name'] ?? null;
                    if (is_string($value) && trim($value) !== '') {
                        $skus[trim($value)] = true;
                    }
                }
            }
        };

        $collect($item);
        foreach ((array) ($item['variations'] ?? []) as $variation) {
            if (is_array($variation)) {
                $collect($variation);
            }
        }

        return array_keys($skus);
    }

    /**
     * Mercado Livre error reduced to safe fields.
     *
     * @param array<string, mixed> $body
     */
    public static function sanitizeError(int $status, array $body, string $operation): array
    {
        $causes = [];
        foreach (array_slice(is_array($body['cause'] ?? null) ? $body['cause'] : [], 0, self::MAX_CAUSES) as $cause) {
            if (!is_array($cause)) {
                continue;
            }
            $causes[] = array_filter([
                'code' => self::safeText($cause['code'] ?? null),
                'type' => self::safeText($cause['type'] ?? null),
                'message' => self::safeText($cause['message'] ?? null),
                'references' => is_array($cause['references'] ?? null)
                    ? array_values(array_filter(array_map(self::safeText(...), array_slice($cause['references'], 0, 10))))
                    : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        }

        return array_filter([
            'success' => false,
            'operation' => $operation,
            'error' => 'mercadolivre_error',
            'http_status' => $status,
            'ml_error' => self::safeText($body['error'] ?? null),
            'message' => self::safeText($body['message'] ?? null) ?? ($status === 0 ? 'Mercado Livre indisponível ou sem resposta' : null),
            'causes' => $causes,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    private function failureFromLastError(string $operation): array
    {
        $error = $this->client->getLastError();

        return self::sanitizeError(
            (int) ($error['status'] ?? 0),
            is_array($error['body'] ?? null) ? $error['body'] : [],
            $operation
        );
    }

    /** @param array<string, mixed> $body */
    private static function itemSummary(array $body, string $itemId): array
    {
        return array_filter([
            'id' => $body['id'] ?? $itemId,
            'title' => $body['title'] ?? null,
            'price' => $body['price'] ?? null,
            'available_quantity' => $body['available_quantity'] ?? null,
            'status' => $body['status'] ?? null,
            'permalink' => $body['permalink'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function safeText(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        // Defensive: never echo anything that looks like a credential.
        $text = preg_replace('/(Bearer\s+)\S+/i', '$1[redacted]', $text) ?? '';
        $text = preg_replace('/APP_USR-[A-Za-z0-9-]+/', '[redacted]', $text) ?? '';
        $text = preg_replace('/TG-[A-Za-z0-9-]{10,}/', '[redacted]', $text) ?? '';

        return mb_substr($text, 0, self::MAX_TEXT);
    }
}
