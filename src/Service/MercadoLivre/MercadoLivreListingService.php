<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\Fiscal\NcmRules;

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
    /** Mercado Livre Clips limits: MP4/MOV/MPEG/AVI, max 280 MB, active listing. */
    private const CLIP_MAX_BYTES = 280 * 1024 * 1024;
    private const CLIP_CONTENT_TYPES = [
        'mp4' => 'video/mp4',
        'mov' => 'video/quicktime',
        'mpeg' => 'video/mpeg',
        'mpg' => 'video/mpeg',
        'avi' => 'video/x-msvideo',
    ];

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

    /**
     * True when the title, description or an attribute value says the product is a replica ("réplica", "replica",
     * "réplicas"), the owner's rule: never publish one (api-platform-integration#422).
     *
     * @param array<string, mixed> $item
     */
    public static function isReplica(array $item): bool
    {
        $texts = [(string) ($item['title'] ?? '')];
        if (is_array($item['description'] ?? null)) {
            $texts[] = (string) ($item['description']['plain_text'] ?? '');
        }
        foreach ((array) ($item['attributes'] ?? []) as $attribute) {
            if (is_array($attribute)) {
                $texts[] = (string) ($attribute['value_name'] ?? '');
            }
        }

        return (bool) preg_match('/\br[eé]plicas?\b/iu', implode(' ', $texts));
    }

    /** @param array<string, mixed> $item */
    public function createItem(People $provider, string $sellerId, array $item, bool $validateOnly, bool $pauseAfterCreate): array
    {
        // Owner rule (api-platform-integration#611): no product is published without NCM. The NCM comes in the
        // payload (ncm, or fiscal_information.ncm) and is registered as fiscal data of the SKU after publishing;
        // it is not a field of POST /items, so it never goes in the body.
        $ncm = NcmRules::fromListing($item);
        $item = NcmRules::stripFromListing($item);
        if ($ncm === null) {
            return [
                'success' => false,
                'published' => false,
                'valid' => false,
                'error' => 'ncm_required',
                'message' => 'Informe o NCM (8 dígitos) do produto em "ncm": sem NCM a venda não imprime etiqueta, não chega ao ERP e não emite nota. A fonte principal é a NF-e de compra do fornecedor.',
            ];
        }

        if ($validateOnly) {
            $result = $this->client->validateItem($item, $provider);
            if ($result['status'] >= 200 && $result['status'] < 300) {
                return ['success' => true, 'validate_only' => true, 'valid' => true, 'published' => false];
            }

            return ['validate_only' => true, 'valid' => false, 'published' => false]
                + self::sanitizeError($result['status'], $result['body'], 'validate_item');
        }

        // Owner rule (api-platform-integration#422): a replica product is never published.
        if (self::isReplica($item)) {
            return [
                'success' => false,
                'published' => false,
                'error' => 'replica_not_allowed',
                'message' => 'Produto réplica não é publicado no Mercado Livre.',
            ];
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
            'ncm' => $ncm,
            'success' => true,
            'published' => true,
            'item_id' => $itemId,
            'permalink' => $created['body']['permalink'] ?? null,
            'status' => $created['body']['status'] ?? null,
            'paused_after_create' => false,
        ];

        $fiscal = $this->registerNcm($provider, $item, $skus[0], $ncm);
        $response['ncm_registered'] = $fiscal === null;
        if ($fiscal !== null) {
            $response['warning_ncm'] = $fiscal;
        }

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

    /**
     * Registers the NCM as the fiscal data of the SKU (POST /items/fiscal_information). Null on success, else the reason;
     * a failure never undoes the publication, the products:ncm:propagate command sends it later.
     *
     * @param array<string, mixed> $item
     */
    private function registerNcm(People $provider, array $item, string $sku, string $ncm): ?string
    {
        $payload = NcmRules::fiscalPayload(null, $sku, (string) ($item['title'] ?? ''), $ncm);
        $result = $this->client->requestRaw('POST', '/items/fiscal_information', (string) json_encode($payload, JSON_UNESCAPED_UNICODE), 'application/json', $provider);
        $status = (int) ($result['status'] ?? 0);

        return $status >= 200 && $status < 300 ? null : 'NCM não registrado no Mercado Livre (HTTP ' . $status . '); rode products:ncm:propagate.';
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
     * Clips of a listing and their moderation status per site. A listing
     * without clips is success with an empty list, not an error.
     */
    public function getItemClips(People $provider, string $itemId): array
    {
        $result = $this->client->getItemClips($itemId, $provider);
        if ($result['status'] === 404 && stripos((string) ($result['body']['message'] ?? ''), 'no clips') !== false) {
            return ['success' => true, 'item_id' => $itemId, 'clips' => []];
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            return ['item_id' => $itemId] + self::clipError($result['status'], $result['body'], 'get_item_clips');
        }

        $clips = [];
        foreach ((array) ($result['body']['clips'] ?? []) as $clip) {
            if (!is_array($clip)) {
                continue;
            }
            $metadata = [];
            foreach ((array) ($clip['metadata'] ?? []) as $meta) {
                if (is_array($meta)) {
                    $metadata[] = array_filter([
                        'site_id' => self::safeText($meta['site_id'] ?? null),
                        'status' => self::safeText($meta['status'] ?? $meta['moderation_status'] ?? null),
                    ], static fn (mixed $value): bool => $value !== null);
                }
            }
            $clips[] = array_filter([
                'clip_uuid' => self::safeText($clip['clip_uuid'] ?? null),
                'metadata' => $metadata,
            ], static fn (mixed $value): bool => $value !== null && $value !== []);
        }

        return ['success' => true, 'item_id' => $itemId, 'clips' => $clips];
    }

    /**
     * Uploads a clip to an active listing. Format and size are checked
     * locally (extension + magic bytes); duration/resolution/moderation are
     * Mercado Livre's call and its sanitized error is returned verbatim.
     */
    public function uploadItemClip(People $provider, string $itemId, string $filename, string $content, ?string $siteId = null): array
    {
        $filename = basename(trim($filename));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $contentType = self::CLIP_CONTENT_TYPES[$extension] ?? null;
        if ($contentType === null || $content === '' || !self::looksLikeVideo($extension, $content)) {
            return [
                'success' => false,
                'item_id' => $itemId,
                'error' => 'invalid_video',
                'message' => 'Envie um vídeo MP4, MOV, MPEG ou AVI válido (vertical, 10-61s, mín. 360x640).',
            ];
        }
        if (strlen($content) > self::CLIP_MAX_BYTES) {
            return [
                'success' => false,
                'item_id' => $itemId,
                'error' => 'video_too_large',
                'message' => 'O clip excede o máximo de 280 MB do Mercado Livre.',
            ];
        }

        // Clips only attach to active listings; fail before uploading bytes.
        $item = $this->client->getItem($itemId, $provider);
        if (!is_array($item)) {
            return ['item_id' => $itemId] + $this->failureFromLastError('upload_item_clip');
        }
        if (($item['status'] ?? null) !== 'active') {
            return [
                'success' => false,
                'item_id' => $itemId,
                'error' => 'item_not_active',
                'message' => 'Clips só podem ser enviados para anúncios ativos; status atual: ' . (string) ($item['status'] ?? 'desconhecido') . '.',
            ];
        }

        $siteId = strtoupper(trim((string) $siteId));
        if (preg_match('/^[A-Z]{3}$/', $siteId) !== 1) {
            $siteId = substr(strtoupper($itemId), 0, 3);
        }

        $result = $this->client->uploadItemClip($itemId, $filename, $content, $contentType, $siteId, $provider);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            return ['item_id' => $itemId] + self::clipError($result['status'], $result['body'], 'upload_item_clip');
        }

        return array_filter([
            'success' => true,
            'item_id' => $itemId,
            'clip_uuid' => self::safeText($result['body']['clip_uuid'] ?? null),
            'status' => self::safeText($result['body']['status'] ?? null) ?? 'accepted',
            'site_ids' => is_array($result['body']['site_ids'] ?? null)
                ? array_values(array_filter(array_map(self::safeText(...), $result['body']['site_ids'])))
                : [$siteId],
            'moderation' => 'Clip enviado; entra em moderação do Mercado Livre (24-48h). Confira com mercadolivre_get_item_clips.',
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    private static function looksLikeVideo(string $extension, string $content): bool
    {
        return match ($extension) {
            // ISO-BMFF (MP4/MOV): size + "ftyp" box at offset 4.
            'mp4', 'mov' => strlen($content) > 8 && substr($content, 4, 4) === 'ftyp',
            'avi' => str_starts_with($content, 'RIFF') && substr($content, 8, 4) === 'AVI ',
            'mpeg', 'mpg' => str_starts_with($content, "\x00\x00\x01\xBA") || str_starts_with($content, "\x00\x00\x01\xB3"),
            default => false,
        };
    }

    /** Sanitized ML error, plus the seller-panel path when Clips API is policy-blocked. */
    private static function clipError(int $status, array $body, string $operation): array
    {
        $error = self::sanitizeError($status, $body, $operation);
        if ($status === 403) {
            $error['hint'] = 'O Mercado Livre recusou a API de Clips para este app/anúncio (403). Reconectar a conta não resolve: suba o vídeo pela tela do vendedor (Central de Vendedores > Marketing > Clips > Enviar um vídeo) e vincule ao anúncio ativo.';
        }

        return $error;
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
            'ml_error' => self::safeText($body['error'] ?? $body['error_status'] ?? null),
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
