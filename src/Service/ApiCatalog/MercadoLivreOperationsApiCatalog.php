<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Endpoints of the panel, declared for the API catalog; their controllers check the company. */
final class MercadoLivreOperationsApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivreOperations';
    protected const KEYWORDS = 'mercado livre full estoque depósito notificação webhook';

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/full/stock' => self::read(
                'Reads the Mercado Livre Full (fulfillment) stock of a listing (item_id: one inventory_id per variation) or of up to 10 inventory_ids: total, available (for sale) and not available (fora de venda: damaged, lost, withdrawal, transfer, internal_process, no_fiscal_coverage, not_supported, with conditions when conditions=true). Full stock is NEVER sellable ERP stock (api-platform-products#75).',
                query: [
                    'item_id' => ['type' => 'string', 'pattern' => '^ML[A-Z][0-9]{5,15}$'],
                    'inventory_id' => ['type' => 'string', 'description' => 'Up to 10 inventory ids. Comma separated.'],
                    'conditions' => ['type' => 'boolean'],
                ],
            ),
            'GET ' . self::BASE . '/full/operations' => self::read(
                'Lists the Full stock operations of an inventory_id (inbound_reception = entrada, sale_confirmation/cancelation, sale_return, withdrawal_*, transfer_*, adjustment...) with the available/not available delta and the resulting stock. GET /stock/fulfillment/operations/search: at most 60 days per query, 12 months back, default last 15 days (date_from < date_to). Use scroll from the previous answer for the next page.',
                query: [
                    'inventory_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{4,20}$', 'description' => 'Full inventory_id.'],
                    'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                    'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                    'type' => ['type' => 'string', 'pattern' => '^[A-Za-z_]{3,40}$', 'description' => 'e.g. inbound_reception, sale_confirmation.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                    'scroll' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9+/=:_-]{1,600}$'],
                ],
                required: ['inventory_id'],
            ),
            'GET ' . self::BASE . '/full/operations/{operationId}' => self::read(
                'Reads one Full stock operation.',
                params: [
                    'operationId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/full/replenishment' => self::read(
                'Mercado Livre Full replenishment planning: the suggested quantity, shipping urgency (URGENT, THIS_WEEK, NEXT_WEEK...), deadline and frequency, 30-day sales, days out of stock and whether the product is eligible to the AGING benefit (may cover storage charges of aged units). With user_product_id reads one product; without it, a page (20 max) of the seller\'s products by priority.',
                query: [
                    'country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$'],
                    'shipping_urgency' => ['type' => 'string', 'description' => 'URGENT, THIS_WEEK, NEXT_WEEK... Comma separated.'],
                    'product_tags' => ['type' => 'string', 'description' => 'Product tags. Comma separated.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
            ),
            'GET ' . self::BASE . '/full/report' => self::read(
                'Full report of a page (20 max) of products: planning (suggestion, urgency, AGING eligibility) + Full stock per inventory_id (available, not available by status, pending-entry ESTIMATE) with totals. Read-only; Full stock never counts as sellable ERP stock.',
                query: [
                    'country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$'],
                    'shipping_urgency' => ['type' => 'string', 'description' => 'URGENT, THIS_WEEK, NEXT_WEEK... Comma separated.'],
                    'product_tags' => ['type' => 'string', 'description' => 'Product tags. Comma separated.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
            ),
            'GET ' . self::BASE . '/full/age' => self::read(
                'ESTIMATED age of the available Full stock of an inventory_id by band (0-30, 31-60, 61-90, 91-180, 181-270, 271-365, 366+ days; FIFO over the last 12 months of operations, because Mercado Livre publishes no stock-age API) and, only when rates (R$ per unit per band) are informed, the storage-cost estimate; without rates the cost is null (the tariff is not published by API). Reads up to ~40 pages: use sparingly.',
                query: [
                    'inventory_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{4,20}$', 'description' => 'Full inventory_id.'],
                    'rates' => ['type' => 'string', 'description' => 'Optional cost per unit in R$ by band, e.g. "0-30=0.1,31-60=0.2".'],
                ],
                required: ['inventory_id'],
            ),
            'POST ' . self::BASE . '/full/sync' => self::write(
                'Runs now the Full replenishment sync into the ERP: reads the Mercado Livre planning (read-only there) and stores the suggested quantity and the stock the channel reports on the ERP Full warehouse (the routine does the same daily). Never changes sellable stock or anything at Mercado Livre. Answers before/after (rows and changed products) and logs both.',
                fields: [
                    'country' => ['type' => 'string', 'pattern' => '^[A-Z]{2}$'],
                ],
            ),
            'GET ' . self::BASE . '/notifications/topics' => self::read(
                'Notification (webhook) topics of Mercado Livre: each one with its group, how the integration handles it (sync = local copy refreshed, attention = may need the seller, info, archive), the MCP tool that reads the news, how many events arrived in the last days by status and whether the topic is recommended. Also says where to subscribe the topics: that is a setting of the application in the Mercado Livre panel (no API).',
                query: [
                    'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30],
                ],
            ),
            'GET ' . self::BASE . '/notifications' => self::read(
                'Notifications (webhook events) received, newest first, from the integration queue: topic, actions, resource, status (queued|processing|processed|error; pending = not processed), what the system did (summary), whether it needs the seller (attention=true: unanswered question, new message, claim with seller action, promotion candidate) and which tool opens it (tool + tool_args). Filter by topic, status, attention_only and since. Use it as the inbox of what happened in Mercado Livre.',
                query: [
                    'topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see GET /marketplace/integrations/mercadolivre/notifications/topics).'],
                    'status' => ['type' => 'string', 'enum' => ['queued', 'processing', 'processed', 'error', 'pending']],
                    'attention' => ['type' => 'boolean'],
                    'since' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000],
                ],
            ),
            'GET ' . self::BASE . '/notifications/{eventId}' => self::read(
                'One notification event with the reaction of the system (summary, attention, detail, tool to open it).',
                params: [
                    'eventId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,18}$', 'description' => 'Event id (from GET /marketplace/integrations/mercadolivre/notifications).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/notifications/missed-feeds' => self::read(
                'Notifications Mercado Livre could not deliver (no HTTP 200 after 8 tries; GET /missed_feeds?app_id=, kept only 2 days), optionally of one topic. Read-only; use POST /marketplace/integrations/mercadolivre/notifications/missed-feeds/reprocess to process them.',
                query: [
                    'topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see GET /marketplace/integrations/mercadolivre/notifications/topics).'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000],
                ],
            ),
            'POST ' . self::BASE . '/notifications/{eventId}/retry' => self::write(
                'Puts a FAILED notification event (status error, after the automatic retries) back in the integration queue to be processed again; the worker reprocesses it idempotently. Answers before/after. Events that are not in error are refused.',
                params: [
                    'eventId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,18}$', 'description' => 'Event id (from GET /marketplace/integrations/mercadolivre/notifications).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/notifications/missed-feeds/reprocess' => self::write(
                'Reads GET /missed_feeds (notifications Mercado Livre could not deliver, kept 2 days) and passes the ones of this seller through the same queue as the webhook, without duplicating what was already received (queued/duplicates counts in the answer; run again if has_more). Optional topic.',
                fields: [
                    'topic' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{3,40}$', 'description' => 'Notification topic, e.g. orders_v2, questions, post_purchase, items_prices (see GET /marketplace/integrations/mercadolivre/notifications/topics).'],
                ],
            ),
        ];
    }
}
