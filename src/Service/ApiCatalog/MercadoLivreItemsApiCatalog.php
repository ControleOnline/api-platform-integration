<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** What the panel endpoints did not cover (Controller\MercadoLivre\ItemsController). */
final class MercadoLivreItemsApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivreItems';
    protected const KEYWORDS = 'mercado livre anúncio conta';

    /** "METHOD /path" after BASE => tool of McpBusinessTools that runs it, with its validation and company check. */
    public const TOOLS = [
        'GET /connection' => 'mercadolivre_status',
        'GET /seller' => 'mercadolivre_get_current_user',
        'GET /items' => 'mercadolivre_search_items',
        'GET /items/{item_id}/description' => 'mercadolivre_get_item_description',
        'GET /items/{item_id}/clips' => 'mercadolivre_get_item_clips',
        'GET /categories/{category_id}' => 'mercadolivre_get_category',
        'GET /categories/{category_id}/attributes' => 'mercadolivre_get_category_attributes',
        'GET /seller-orders' => 'mercadolivre_search_orders',
        'POST /seller-orders/import' => 'mercadolivre_import_orders',
        'POST /items/import' => 'mercadolivre_import_products',
        'POST /items' => 'mercadolivre_create_item',
        'PATCH /items/{item_id}' => 'mercadolivre_update_item',
        'PUT /items/{item_id}/description' => 'mercadolivre_update_item_description',
        'PUT /items/{item_id}/status' => 'mercadolivre_update_item_status',
        'POST /items/{item_id}/sync' => 'mercadolivre_sync_item',
        'POST /items/{item_id}/clips' => 'mercadolivre_upload_item_clip',
    ];

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/connection' => self::read(
                'Returns the connected Mercado Livre status without exposing tokens.',
            ),
            'GET ' . self::BASE . '/seller' => self::read(
                'Reads the connected Mercado Livre seller identity.',
            ),
            'GET ' . self::BASE . '/items' => self::read(
                'Lists item ids for the connected seller with offset pagination.',
                query: [
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ],
            ),
            'GET ' . self::BASE . '/items/{item_id}/description' => self::read(
                'Reads a Mercado Livre listing description.',
                params: [
                    'item_id' => ['type' => 'string', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/items/{item_id}/clips' => self::read(
                'Lists the clips (short vertical videos) of a Mercado Livre listing with moderation status per site. Check it 24-48h after POST /marketplace/integrations/mercadolivre/items/{item_id}/clips.',
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/categories/{category_id}' => self::read(
                'Reads Mercado Livre category metadata.',
                params: [
                    'category_id' => ['type' => 'string', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/categories/{category_id}/attributes' => self::read(
                'Reads the attributes of a Mercado Livre category (required/optional, allowed values, units). Read it before POST /marketplace/integrations/mercadolivre/items.',
                params: [
                    'category_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Leaf category id, e.g. MLB1234.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/seller-orders' => self::read(
                'Lists recent Mercado Livre orders for the connected seller.',
                query: [
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'status' => ['type' => 'string'],
                ],
            ),
            'POST ' . self::BASE . '/seller-orders/import' => self::write(
                'Imports recent Mercado Livre seller orders into local Order records. Skips already imported ids.',
                fields: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'status' => ['type' => 'string'],
                ],
            ),
            'POST ' . self::BASE . '/items/import' => self::write(
                'Imports or updates products from the connected Mercado Livre seller into the selected local showcase. Does not publish or edit remote listings.',
                fields: [
                    'showcase_id' => ['type' => 'integer', 'minimum' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ],
                required: ['showcase_id'],
            ),
            'POST ' . self::BASE . '/items' => self::write(
                'Creates a Mercado Livre listing for the connected seller. Safe defaults: pause_after_create=true pauses the listing right after creation and reports the final status; validate_only=true only validates the payload with /items/validate and creates nothing. A listing whose seller_custom_field (SKU) already exists for this seller is refused and the existing item id is returned (never duplicates). Read GET /marketplace/integrations/mercadolivre/categories/{category_id}/attributes first.',
                fields: [
                    'item' => ['type' => 'object', 'minProperties' => 1, 'description' => 'Complete Mercado Livre item payload as documented for POST /items: title (or family_name for user-product categories, e.g. MLB3843, which forbid title: when family_name is present title is removed before sending), category_id, price, currency_id (BRL), available_quantity, buying_mode (buy_it_now), listing_type_id, condition, pictures [{source}], attributes [{id, value_name|value_id}], optional variations, shipping, sale_terms and seller_custom_field (SKU). The description is not part of this payload: use PUT /marketplace/integrations/mercadolivre/items/{item_id}/description after creating.'],
                    'validate_only' => ['type' => 'boolean', 'description' => 'true: only validate, nothing is published.'],
                    'pause_after_create' => ['type' => 'boolean', 'description' => 'true (default): pause the listing immediately after creation so it is not sold before review.'],
                ],
                required: ['item'],
            ),
            'PATCH ' . self::BASE . '/items/{item_id}' => self::write(
                'Updates fields of an existing Mercado Livre listing. Only the given fields change. Allowed fields: title, price, available_quantity, pictures, attributes, variations, shipping, sale_terms, video_id, condition, seller_custom_field. Use PUT /marketplace/integrations/mercadolivre/items/{item_id}/status for status and PUT /marketplace/integrations/mercadolivre/items/{item_id}/description for the description.',
                fields: [
                    'fields' => ['type' => 'object', 'minProperties' => 1, 'properties' => ['title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'price' => ['type' => 'number', 'exclusiveMinimum' => 0], 'available_quantity' => ['type' => 'integer', 'minimum' => 0], 'pictures' => ['type' => 'array', 'items' => ['type' => 'object']], 'attributes' => ['type' => 'array', 'items' => ['type' => 'object']], 'variations' => ['type' => 'array', 'items' => ['type' => 'object']], 'shipping' => ['type' => 'object'], 'sale_terms' => ['type' => 'array', 'items' => ['type' => 'object']], 'video_id' => ['type' => 'string'], 'condition' => ['type' => 'string', 'enum' => ['new', 'used', 'not_specified']], 'seller_custom_field' => ['type' => 'string', 'maxLength' => 255]], 'additionalProperties' => false],
                ],
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['fields'],
            ),
            'PUT ' . self::BASE . '/items/{item_id}/description' => self::write(
                'Replaces the plain-text description of a Mercado Livre listing.',
                fields: [
                    'plain_text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50000],
                ],
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['plain_text'],
            ),
            'PUT ' . self::BASE . '/items/{item_id}/status' => self::write(
                'Pauses, reactivates or closes a Mercado Livre listing. Closing is permanent on Mercado Livre and requires confirm_close=true.',
                fields: [
                    'status' => ['type' => 'string', 'enum' => ['active', 'paused', 'closed']],
                    'confirm_close' => ['type' => 'boolean'],
                ],
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['status'],
            ),
            'POST ' . self::BASE . '/items/{item_id}/sync' => self::write(
                'Pushes stock (and price, when the integration supports it) of the local product linked to this listing to Mercado Livre, reusing the existing integration sync. Fails with a clear message when the listing is not linked to a local product.',
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/items/{item_id}/clips' => self::write(
                'Uploads a clip (short vertical video) to an ACTIVE Mercado Livre listing. Requirements: MP4/MOV/MPEG/AVI, vertical, 10-61 seconds, minimum 360x640, with audio. Send the file as video_base64 (max 16 MB decoded over MCP; compress larger files first). The clip enters Mercado Livre moderation for 24-48h: verify later with GET /marketplace/integrations/mercadolivre/items/{item_id}/clips. If Mercado Livre answers 403 (PolicyAgent), the Clips API is not enabled for this app/listing and the video must be uploaded in the seller panel instead.',
                fields: [
                    'filename' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 255, 'description' => 'File name with extension .mp4, .mov, .mpeg or .avi.'],
                    'video_base64' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 22369624, 'description' => 'Base64 of the raw video file (no data: prefix).'],
                    'site_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'description' => 'Site of the listing, e.g. MLB. Defaults to the item id prefix.'],
                ],
                params: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['filename', 'video_base64'],
            ),
        ];
    }
}
