<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Shopee endpoints (Controller\Shopee\ShopController): the single declaration of their input. */
final class ShopeeApiCatalog implements ApiCatalogContributorInterface
{
    public const BASE = '/marketplace/integrations/shopee';

    private const COMPANY = ['company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company id from GET /my-companies.']];
    private const ITEM = ['item_id' => ['type' => 'integer', 'minimum' => 1]];
    private const MODEL = ['model_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Variation id; 0 (default) for items without variations.']];
    private const ORDER = ['order_sn' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]];
    private const ITEM_STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING', 'SELLER_DELETE', 'SHOPEE_DELETE'];
    private const ORDER_STATUSES = [
        'UNPAID', 'READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'COMPLETED', 'IN_CANCEL', 'CANCELLED', 'INVOICE_PENDING',
        'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'RETRY_SHIP',
    ];

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/connection' => self::read(
                'Shopee shop connection of the company (shop id, last sync, last error). Never returns tokens.',
            ),
            'GET ' . self::BASE . '/items' => self::read(
                'Lists the shop products with SKU, price and available stock. Use next_offset to paginate.',
                [
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'statuses' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::ITEM_STATUSES], 'maxItems' => 6],
                ],
            ),
            'GET ' . self::BASE . '/items/{item_id}' => self::read(
                'Reads one Shopee product with its variations (model id, SKU, price, stock).',
                params: self::ITEM,
            ),
            'GET ' . self::BASE . '/orders' => self::read(
                'Lists Shopee orders created between created_from and created_to (ISO-8601; default last 7 days, max 15-day window). Use next_cursor to paginate. Buyer PII is not returned.',
                [
                    'created_from' => ['type' => 'string'],
                    'created_to' => ['type' => 'string'],
                    'cursor' => ['type' => 'string'],
                    'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'status' => ['type' => 'string', 'enum' => self::ORDER_STATUSES],
                ],
            ),
            'GET ' . self::BASE . '/orders/{order_sn}' => self::read(
                'Reads one Shopee order with items (SKU, quantity, unit price), packages and carrier.',
                params: self::ORDER,
            ),
            'GET ' . self::BASE . '/orders/{order_sn}/tracking' => self::read(
                'Tracking number of a shipped Shopee order (optionally of one package).',
                ['package_number' => ['type' => 'string', 'maxLength' => 64]],
                self::ORDER,
            ),
            'POST ' . self::BASE . '/orders/import' => self::write(
                'Imports recent Shopee orders as local sale orders (idempotent by order_sn; items linked by SKU).',
                ['created_from' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
            ),
            'PUT ' . self::BASE . '/items/{item_id}/stock' => self::write(
                'Sets the seller stock of one Shopee product or variation.',
                self::MODEL + ['stock' => ['type' => 'integer', 'minimum' => 0]],
                ['stock'],
                self::ITEM,
            ),
            'PUT ' . self::BASE . '/items/{item_id}/price' => self::write(
                'Sets the original price of one Shopee product or variation.',
                self::MODEL + ['price' => ['type' => 'number', 'exclusiveMinimum' => 0]],
                ['price'],
                self::ITEM,
            ),
            'PATCH ' . self::BASE . '/items/{item_id}' => self::write(
                'Updates name, SKU and/or description of an existing Shopee product (creating listings is not supported).',
                [
                    'item_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    'item_sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    'description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000],
                ],
                params: self::ITEM,
            ),
            'POST ' . self::BASE . '/stock/sync' => self::write(
                'Sends the local available stock of the company products (matched by SKU to item or variation SKU) to Shopee; unchanged quantities are skipped.',
                [
                    'skus' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 500],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000],
                ],
            ),
        ];
    }

    private static function read(string $description, array $query = [], array $params = []): array
    {
        return [
            'area' => 'marketplaces',
            'resource' => 'Shopee',
            'description' => $description,
            'params' => $params,
            'query' => self::COMPANY + $query,
            'required' => ['company_id'],
        ];
    }

    private static function write(string $description, array $fields, array $required = [], array $params = []): array
    {
        return [
            'area' => 'marketplaces',
            'resource' => 'Shopee',
            'description' => $description,
            'write' => true,
            'params' => $params,
            'body' => [
                'type' => 'object',
                'properties' => self::COMPANY + $fields,
                'required' => ['company_id', ...$required],
                'additionalProperties' => false,
            ],
        ];
    }
}
