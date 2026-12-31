<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Amazon endpoints (Controller\Amazon\SellerController): the single declaration of their input. */
final class AmazonApiCatalog extends CompanyApiCatalog
{
    protected const AREA = 'marketplaces';
    protected const RESOURCE = 'Amazon';

    public const BASE = '/marketplace/integrations/amazon';

    // The SKU travels as a parameter, not in the path: it may contain slashes.
    private const SKU = ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128]];
    private const SKUS = ['skus' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 50]];

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/connection' => self::read(
                'Amazon seller connection of the company (seller id, region, marketplaces, last sync). Never returns tokens.',
            ),
            'GET ' . self::BASE . '/orders' => self::read(
                'Lists Amazon orders created after created_after (ISO-8601, default 7 days ago). Use next_token to paginate. Buyer PII is not returned.',
                [
                    'created_after' => ['type' => 'string'],
                    'next_token' => ['type' => 'string'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'statuses' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ),
            'GET ' . self::BASE . '/orders/{order_id}' => self::read(
                'Reads one Amazon order with its items (SKU, ASIN, quantities, prices).',
                params: ['order_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]],
            ),
            'GET ' . self::BASE . '/listings' => self::read(
                'Lists the seller listings (SKU, ASIN, status, quantity). Use page_token to paginate.',
                ['page_token' => ['type' => 'string'], 'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20]],
            ),
            'GET ' . self::BASE . '/listing' => self::read(
                'Reads one seller listing by SKU with offers, availability and issues.',
                self::SKU,
                required: ['sku'],
            ),
            'GET ' . self::BASE . '/catalog' => self::read(
                'Searches the Amazon catalog by keywords (ASIN, title, brand).',
                ['keywords' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200]],
                required: ['keywords'],
            ),
            'GET ' . self::BASE . '/inventory' => self::read(
                'FBA inventory summaries (fulfillable and total quantity) of the seller, optionally by SKU.',
                self::SKUS + ['next_token' => ['type' => 'string']],
            ),
            'GET ' . self::BASE . '/feeds/{feed_id}' => self::read(
                'Status of an asynchronous feed (e.g. stock sync) and, when DONE, its processing summary and issues.',
                params: ['feed_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]],
            ),
            'POST ' . self::BASE . '/orders/import' => self::write(
                'Imports recent Amazon orders as local sale orders (idempotent by Amazon order id; items linked by SKU).',
                ['created_after' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]],
            ),
            'PUT ' . self::BASE . '/listing/quantity' => self::write(
                'Sets the merchant-fulfilled stock of one SKU on Amazon.',
                self::SKU + ['quantity' => ['type' => 'integer', 'minimum' => 0]],
                ['sku', 'quantity'],
            ),
            'PUT ' . self::BASE . '/listing/price' => self::write(
                'Sets the offer price (with tax) of one SKU on Amazon.',
                self::SKU + [
                    'amount' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
                ],
                ['sku', 'amount'],
            ),
            'POST ' . self::BASE . '/stock/sync' => self::write(
                'Sends the local available stock of the company products (matched by SKU) to Amazon in one asynchronous feed. Track it with GET ' . self::BASE . '/feeds/{feed_id}.',
                self::SKUS + ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000]],
            ),
        ];
    }
}
