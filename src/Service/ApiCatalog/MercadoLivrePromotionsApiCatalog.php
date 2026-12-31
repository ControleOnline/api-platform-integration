<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Endpoints of the panel, declared for the API catalog; their controllers check the company. */
final class MercadoLivrePromotionsApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivrePromotions';
    protected const KEYWORDS = 'mercado livre promoção campanha publicidade anúncios patrocinados';

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/promotions' => self::read(
                'Lists the promotions and campaigns of the Mercado Livre seller: id, type (DEAL, SELLER_CAMPAIGN, MARKETPLACE_CAMPAIGN, SMART, ...), status, name and dates, with counts per type and status.',
            ),
            'GET ' . self::BASE . '/promotions/{promotionId}' => self::read(
                'Reads one promotion and, with include_items=true, its items (…/items; status=candidate lists the eligible items) with price, reference price and credibility range. Page with search_after from paging.',
                query: [
                    'promotion_type' => ['type' => 'string', 'enum' => ['DEAL', 'MARKETPLACE_CAMPAIGN', 'DOD', 'LIGHTNING', 'VOLUME', 'PRICE_DISCOUNT', 'PRE_NEGOTIATED', 'SELLER_CAMPAIGN', 'SMART', 'PRICE_MATCHING', 'UNHEALTHY_STOCK', 'SELLER_COUPON_CAMPAIGN']],
                    'items' => ['type' => 'string', 'enum' => ['1', '0'], 'description' => '0 leaves the items out (default 1).'],
                    'status' => ['type' => 'string', 'pattern' => '^[a-z_]{3,30}$', 'description' => 'Item status filter, e.g. candidate, started, pending.'],
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'search_after' => ['type' => 'string', 'maxLength' => 600],
                ],
                params: [
                    'promotionId' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Promotion id, e.g. P-MLB1806015 or C-MLB14160.', 'minLength' => 1],
                ],
                required: ['promotion_type'],
            ),
            'POST ' . self::BASE . '/promotions' => self::write(
                'Creates a manual seller campaign. Exception: campaigns normally come from Mercado Livre invitations. Dates are local AAAA-MM-DDTHH:MM:SS, start today or later, up to 14 days; a campaign with the same name is refused. Answers with the created campaign and logs the change. Add items afterwards with POST /marketplace/integrations/mercadolivre/items/{itemId}/promotions.',
                fields: [
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    'start_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$'],
                    'finish_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$'],
                ],
                required: ['name', 'start_date', 'finish_date'],
            ),
            'GET ' . self::BASE . '/items/{itemId}/promotions' => self::read(
                'Reads the promotions of one Mercado Livre listing: status per promotion (candidate = can join), current price, reference price (original_price) and the credibility range (min, maximum credible and suggested price) Mercado Livre accepts. Read it before POST /marketplace/integrations/mercadolivre/items/{itemId}/promotions.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/items/{itemId}/promotions' => self::write(
                'Joins a Mercado Livre listing to a promotion by price. DEAL and SELLER_CAMPAIGN need promotion_id and the listing must be a candidate there; PRICE_DISCOUNT (individual discount) needs start_date and finish_date (local AAAA-MM-DDTHH:MM:SS, today or later, up to 14 days). deal_price must be below the reference price, a 5% to 80% discount and inside the credible range Mercado Livre reports; top_deal_price (optional) is for top buyers and below deal_price. Reads before, refuses invalid requests without sending, reads after, answers with before/after and logs the change. The listing base price is not changed. Read GET /marketplace/integrations/mercadolivre/items/{itemId}/promotions first.',
                fields: [
                    'promotion_type' => ['type' => 'string', 'enum' => ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT']],
                    'promotion_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Required for DEAL and SELLER_CAMPAIGN.'],
                    'deal_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'top_deal_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'start_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$', 'description' => 'PRICE_DISCOUNT only.'],
                    'finish_date' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}$', 'description' => 'PRICE_DISCOUNT only.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['promotion_type', 'deal_price'],
            ),
            'DELETE ' . self::BASE . '/items/{itemId}/promotions' => self::remove(
                'Removes a Mercado Livre listing from one promotion. Only sends when the listing is in that promotion, reads after, answers with before/after and logs the change. Never bulk deletes.',
                query: [
                    'promotion_type' => ['type' => 'string', 'enum' => ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT']],
                    'promotion_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$', 'description' => 'Required for DEAL and SELLER_CAMPAIGN.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['promotion_type'],
            ),
            'GET ' . self::BASE . '/ads/advertisers' => self::read(
                'Lists the Product Ads advertisers of the Mercado Livre account: advertiser_id, site_id, names. A 404 "No permissions" means Product Ads is not enabled (Mercado Livre > Meu perfil > Publicidade).',
            ),
            'GET ' . self::BASE . '/ads/campaigns' => self::read(
                'Lists the Product Ads campaigns of the advertiser with status, strategy, daily budget, target ROAS and the metrics of the period (spend = cost, ROAS, ACOS, clicks, prints, sales amount, ...); summary=true adds the total of the period.',
                query: [
                    'advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'],
                    'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'],
                    'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'],
                    'metrics' => ['type' => 'string', 'description' => 'Metrics to return. Comma separated.'],
                    'status' => ['type' => 'string', 'enum' => ['active', 'paused', 'deleted']],
                    'summary' => ['type' => 'boolean'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
            ),
            'GET ' . self::BASE . '/ads/campaigns/{campaignId}' => self::read(
                'Reads one Product Ads campaign with the metrics (spend, ROAS, ACOS, impression share, ...) of the period. Read it before PUT /marketplace/integrations/mercadolivre/ads/campaigns/{campaignId}.',
                query: [
                    'advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'],
                    'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'],
                    'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'],
                    'metrics' => ['type' => 'string', 'description' => 'Metrics to return. Comma separated.'],
                ],
                params: [
                    'campaignId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/ads/campaigns/{campaignId}/ads' => self::read(
                'Lists the ads (ad groups: item, family or catalog) of a Product Ads campaign with their metrics (spend, ROAS, ...) for the period, optionally by status.',
                query: [
                    'advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Product Ads advertiser id; omitted = the MLB advertiser (or the first one).'],
                    'date_from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, at most 90 days back; default 30 days ago.'],
                    'date_to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => 'YYYY-MM-DD, not in the future; default today.'],
                    'metrics' => ['type' => 'string', 'description' => 'Metrics to return. Comma separated.'],
                    'status' => ['type' => 'string', 'pattern' => '^[a-z_]{3,20}$', 'description' => 'e.g. active, paused.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
                params: [
                    'campaignId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'PUT ' . self::BASE . '/ads/campaigns/{campaignId}' => self::write(
                'Pauses/activates a Product Ads campaign and/or changes its daily budget. Reads the campaign before, sends only the fields that really change (nothing when it already has those values), refuses a budget outside 1-100000 or more than 5x the current one in a single change, reads after, answers with before/after and logs the change. Read with GET /marketplace/integrations/mercadolivre/ads/campaigns/{campaignId} first.',
                fields: [
                    'advertiser_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'],
                    'status' => ['type' => 'string', 'enum' => ['active', 'paused']],
                    'budget' => ['type' => 'number', 'minimum' => 1, 'maximum' => 100000, 'description' => 'Average daily budget of the campaign.'],
                ],
                params: [
                    'campaignId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
        ];
    }
}
