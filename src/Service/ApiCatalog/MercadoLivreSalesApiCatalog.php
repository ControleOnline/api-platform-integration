<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Endpoints of the panel, declared for the API catalog; their controllers check the company. */
final class MercadoLivreSalesApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivreSales';
    protected const KEYWORDS = 'mercado livre venda pedido envio fatura avaliação';

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/orders/{id}' => self::read(
                'Reads an order visible to the connected seller.',
                params: [
                    'id' => ['type' => 'string', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/orders/{id}/finance' => self::read(
                'Financial result of a Mercado Livre order: invoices linked to it (sale, marketplace fees, courier, cost of goods, packaging), cost per product and the real profit per item and per order, with checks that the items add up. order_id accepts the local order id or the Mercado Livre order id.',
                params: [
                    'id' => ['type' => 'string', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/orders/{id}/payments' => self::read(
                'Payments of an order: status, method, installments, amounts, taxes, shipping cost, marketplace fee and approval date, with the approved total. Buyer and card data are not returned.',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/orders/{id}/discounts' => self::read(
                'Discounts (campaign, coupon, cashback) that reached an order and who paid each.',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/orders/{id}/shipments' => self::read(
                'Shipment ids and type (forward/return) of an order, with the order status, cancel detail, pack and shipping ids and no buyer personal data.',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/orders/{id}/feedback' => self::read(
                'Feedback of an order: the one the seller gave (sale) and the one the buyer gave (purchase), with rating, fulfilled, reason, message and reply.',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/orders/{id}/feedback' => self::write(
                'Gives the seller feedback of a sale: fulfilled true/false, rating positive/neutral/negative, optional message (up to 160 characters); a not fulfilled sale needs a reason (e.g. OUT_OF_STOCK) and may restock the item. Mercado Livre accepts it only once, so it needs confirm=true and is refused when it already exists. Reads the feedback before and after and answers before/after (also logged).',
                fields: [
                    'fulfilled' => ['type' => 'boolean'],
                    'rating' => ['type' => 'string', 'enum' => ['positive', 'neutral', 'negative']],
                    'message' => ['type' => 'string', 'maxLength' => 160],
                    'reason' => ['type' => 'string', 'pattern' => '^[A-Z_]{3,60}$', 'description' => 'Required when fulfilled is false, e.g. OUT_OF_STOCK.'],
                    'restock_item' => ['type' => 'boolean'],
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the feedback cannot be changed afterwards.'],
                ],
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
                required: ['fulfilled', 'rating', 'confirm'],
            ),
            'POST ' . self::BASE . '/orders/{id}/feedback/reply' => self::write(
                'Replies publicly (up to 160 characters) to the feedback the buyer left on an order; needs a buyer feedback without reply. Reads the feedback before and after and answers before/after (also logged).',
                fields: [
                    'reply' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160],
                ],
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Mercado Livre order id (from GET /marketplace/integrations/mercadolivre/seller-orders).', 'minLength' => 1],
                ],
                required: ['reply'],
            ),
            'GET ' . self::BASE . '/packs/{id}' => self::read(
                'Reads a pack (cart): status, the orders that share it and its shipment.',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/packs/{id}/notes' => self::read(
                'Lists the private notes of a pack (who wrote: seller, collaborator, integrator).',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/packs/{id}/notes' => self::write(
                'Adds a private note (up to 300 characters) to a pack, visible to the seller team, not to the buyer. Reads the notes before and after and answers before/after (also logged without the text).',
                fields: [
                    'note' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300],
                ],
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Pack id (the order pack_id; for an order without pack, the order id).', 'minLength' => 1],
                ],
                required: ['note'],
            ),
            'GET ' . self::BASE . '/shipments/{id}' => self::read(
                'Reads a shipment of the seller: status/substatus, mode, logistic type, tracking, handling limit, estimated delivery, shipping cost and the destination city/state only (no recipient name, phone or street).',
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Shipment id (the order shipping_id).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/shipments/{id}/label' => self::write(
                'Downloads the label of one shipment of the seller as content_base64 (up to 3 MB). Mercado Livre marks the shipment as printed when it is downloaded, so this is a write: it reads the shipment before and after and answers before/after (also logged without the file). Only for shipments ready to ship.',
                fields: [
                    'response_type' => ['type' => 'string', 'enum' => ['pdf', 'zpl2']],
                ],
                params: [
                    'id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Shipment id (the order shipping_id).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/billing/periods' => self::read(
                'Lists the monthly billing periods of Mercado Livre (amount, status, dates), newest first. Mercado Livre limits this to about 5 calls per minute.',
                query: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 24],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                ],
            ),
            'GET ' . self::BASE . '/billing/periods/{key}/payments' => self::read(
                'Payments and releases applied in a billing period (payment id, date, type, method, status, amount, amount in this period, remaining). Use the period key of GET /marketplace/integrations/mercadolivre/billing/periods.',
                query: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000],
                ],
                params: [
                    'key' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', 'description' => 'Period key (AAAA-MM-DD) from GET /marketplace/integrations/mercadolivre/billing/periods.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/billing/payments/{paymentId}/charges' => self::read(
                'Charges and taxes that a billing payment settled (reconciliation): detail id, description, date and the amount applied, with the associated total.',
                query: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000],
                ],
                params: [
                    'paymentId' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,40}$', 'description' => 'payment_id from GET /marketplace/integrations/mercadolivre/billing/periods/{key}/payments.', 'minLength' => 1],
                ],
            ),
        ];
    }
}
