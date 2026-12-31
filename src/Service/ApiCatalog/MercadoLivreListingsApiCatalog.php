<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Endpoints of the panel, declared for the API catalog; their controllers check the company. */
final class MercadoLivreListingsApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivreListings';
    protected const KEYWORDS = 'mercado livre anúncio publicação';

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/listings' => self::read(
                'Reads 1 to 20 listings of the seller in one call: status, sub_status, tags, price, stock, sold, listing type, health and counts of pictures, variations and attributes. include=quality adds the quality score and level and include=visits the lifetime visits of each. Other sellers\' listings come back in not_found.',
                query: [
                    'item_ids' => ['type' => 'string', 'description' => '1 to 20 listing ids. Comma separated.'],
                    'include' => ['type' => 'string', 'description' => 'quality and/or visits. Comma separated.'],
                ],
                required: ['item_ids'],
            ),
            'GET ' . self::BASE . '/listings/{itemId}' => self::read(
                'Reads a Mercado Livre listing by item id.',
                params: [
                    'itemId' => ['type' => 'string', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/variations' => self::read(
                'Variations of a listing: id, price, stock, sold, SKU, attribute combinations (e.g. color/size) and picture ids, with the attributes the listing varies by and the stock/sold totals.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/pictures' => self::read(
                'Pictures of a listing in order (id, url, size), the category limit (max_pictures_per_item) and which variations use each picture.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/attributes' => self::read(
                'Attributes of a listing and the required attributes of its category that are still empty (missing_required; conditionally required ones apart). Variation attributes of listings with variations are not counted as missing.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/quality' => self::read(
                'Quality of a listing: score, level, buckets (pictures, title, technical specs, offer...) and the pending actions with the rule, progress and what to do. available=false when Mercado Livre has no calculation yet.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/moderation' => self::read(
                'Active moderation of a listing: filter name, reason, remedy (what to fix) and the evidence (picture id, category), with the listing status and sub_status. moderated=false when none.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/listing-type' => self::read(
                'Current listing type of a listing and the types Mercado Livre allows now: available, upgrades and downgrades. Use it before POST /marketplace/integrations/mercadolivre/listings/{itemId}/listing-type.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/{itemId}/visits' => self::read(
                'Visits of a listing per day in a window (last 1 to 150 days, optionally ending at a date) plus the lifetime total.',
                query: [
                    'last' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 150],
                    'ending' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/listings/infractions' => self::read(
                'Infractions history of the seller, optionally of one listing and period: date, element, subgroup (PQT picture quality, DESC unusual price, DOMAIN category, DUPLIS duplicates, LINKS contact data...), reason and remedy in Portuguese.',
                query: [
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'],
                    'since' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                    'until' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000],
                ],
            ),
            'POST ' . self::BASE . '/listings/{itemId}/pictures' => self::write(
                'Adds a picture to a listing from a public URL (source) or an already uploaded picture id (picture_id), only one of them. Respects the category picture limit and refuses closed listings. Reads the listing before and after and answers before/after (also logged without the URL).',
                fields: [
                    'source' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 1000, 'description' => 'Public http(s) URL of the image (a new image needs a new file name).'],
                    'picture_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$', 'description' => 'Picture id (from GET /marketplace/integrations/mercadolivre/listings/{itemId}/pictures).'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'PUT ' . self::BASE . '/listings/{itemId}/pictures/order' => self::write(
                'Reorders the pictures of a listing; the first one is the cover. picture_ids must be exactly the current pictures (no more, no less). Reads before and after and answers before/after (also logged).',
                fields: [
                    'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$'], 'description' => 'All current picture ids in the new order.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['picture_ids'],
            ),
            'DELETE ' . self::BASE . '/listings/{itemId}/pictures/{pictureId}' => self::remove(
                'Removes one picture of a listing. Never removes the last picture nor a picture used by a variation (change the variation pictures first). Reads before and after and answers before/after (also logged).',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                    'pictureId' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{5,80}$', 'description' => 'Picture id (from GET /marketplace/integrations/mercadolivre/listings/{itemId}/pictures).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/listings/{itemId}/variations' => self::write(
                'Adds a variation to a listing that already has variations: attribute_combinations with the same attributes as the others and a value that does not repeat, price, available_quantity, picture_ids and optional seller_custom_field (SKU). Refused for a listing without variations or closed. Reads before and after and answers before/after (also logged).',
                fields: [
                    'attribute_combinations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[A-Z0-9_]{2,60}$'], 'value_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'], 'value_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], 'required' => ['id'], 'additionalProperties' => false], 'description' => 'Same attributes as the other variations, with a value that does not repeat.'],
                    'price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'available_quantity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999999],
                    'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 1000], 'description' => 'Picture ids of the listing (or public URLs of new pictures).'],
                    'seller_custom_field' => ['type' => 'string', 'maxLength' => 100],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['attribute_combinations', 'price', 'available_quantity', 'picture_ids'],
            ),
            'PUT ' . self::BASE . '/listings/{itemId}/variations/{variationId}' => self::write(
                'Changes price, available_quantity, picture_ids and/or seller_custom_field of ONE variation; the other variations are kept (every variation id is always sent, Mercado Livre deletes the ones left out). A price change above 50% needs confirm=true. Reads before and after and answers before/after (also logged). For the whole listing price prefer the price automation tools.',
                fields: [
                    'price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'available_quantity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999999],
                    'picture_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 1000], 'description' => 'Picture ids of the listing (or public URLs of new pictures).'],
                    'seller_custom_field' => ['type' => 'string', 'maxLength' => 100],
                    'confirm' => ['type' => 'boolean', 'description' => 'Must be true to confirm the sensitive case described.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                    'variationId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Variation id (from GET /marketplace/integrations/mercadolivre/listings/{itemId}/variations).', 'minLength' => 1],
                ],
            ),
            'DELETE ' . self::BASE . '/listings/{itemId}/variations/{variationId}' => self::remove(
                'Removes one variation. Never removes the last variation (use PUT /marketplace/integrations/mercadolivre/items/{item_id}/status to close). A variation with stock or sales needs confirm=true. Reads before and after and answers before/after (also logged).',
                query: [
                    'confirm' => ['type' => 'boolean', 'description' => 'Must be true to confirm the sensitive case described.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                    'variationId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Variation id (from GET /marketplace/integrations/mercadolivre/listings/{itemId}/variations).', 'minLength' => 1],
                ],
            ),
            'PUT ' . self::BASE . '/listings/{itemId}/attributes' => self::write(
                'Sets attributes of a listing: 1 to 30 of {id, value_id or value_name}. Clearing an attribute (value null) needs confirm=true. Answers before/after of those attributes (also logged). Read GET /marketplace/integrations/mercadolivre/listings/{itemId}/attributes first.',
                fields: [
                    'attributes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[A-Z0-9_]{2,60}$'], 'value_id' => ['type' => ['string', 'null'], 'pattern' => '^[0-9-]{1,20}$'], 'value_name' => ['type' => ['string', 'null'], 'maxLength' => 255]], 'required' => ['id'], 'additionalProperties' => false]],
                    'confirm' => ['type' => 'boolean', 'description' => 'Must be true to confirm the sensitive case described.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['attributes'],
            ),
            'POST ' . self::BASE . '/listings/{itemId}/listing-type' => self::write(
                'Changes the listing type, only to a type Mercado Livre allows now (see GET /marketplace/integrations/mercadolivre/listings/{itemId}/listing-type). It changes fees and exposure, so confirm=true is required. Reads before and after and answers before/after (also logged).',
                fields: [
                    'listing_type_id' => ['type' => 'string', 'pattern' => '^[a-z_]{3,30}$', 'description' => 'e.g. gold_special, gold_pro.'],
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: fees and exposure change.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{6,20}$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['listing_type_id', 'confirm'],
            ),
            'GET ' . self::BASE . '/catalog-eligibility' => self::read(
                'Reads the catalog eligibility of 1 to 20 Mercado Livre listings: status READY_FOR_OPTIN (can be opted into the catalog), ALREADY_OPTED_IN, COMPETING, PRODUCT_INACTIVE, NOT_ELIGIBLE, CLOSED or unknown (never reported as eligible), per variation when the listing has variations, with counts per status. Use it before POST /marketplace/integrations/mercadolivre/items/{itemId}/catalog-optin.',
                query: [
                    'item_ids' => ['type' => 'string', 'description' => '1 to 20 listing ids. Comma separated.'],
                ],
                required: ['item_ids'],
            ),
            'POST ' . self::BASE . '/items/{itemId}/catalog-optin' => self::write(
                'Opts a traditional Mercado Livre listing into the catalog. It only sends when the eligibility read right before says READY_FOR_OPTIN, reads again after, answers with before and after (and the new catalog item id) and logs the change. catalog_product_id must be the catalog product whose datasheet matches what is being sold: the seller confirms it. It changes no price. Read GET /marketplace/integrations/mercadolivre/catalog-eligibility first.',
                fields: [
                    'catalog_product_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Catalog product id, e.g. MLB12345678.'],
                    'variation_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Required when the listing has variations.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['catalog_product_id'],
            ),
            'GET ' . self::BASE . '/items/{itemId}/price-to-win' => self::read(
                'Reads the catalog competition of a Mercado Livre listing live: status (winning, competing = losing to a competitor, sharing_first_place, or no_data when the listing is outside the catalog or Mercado Livre has no reading: never reported as winning), our price, the price to win, the difference, the best competitor (price, free shipping) and the opportunity/boost conditions. With include_offers=true it also lists the offers of the other sellers of the catalog product. Read-only: it changes no price.',
                query: [
                    'offers' => ['type' => 'boolean'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/competition' => self::read(
                'Lists the competition of the catalog listings of the company from the stored readings (scheduled sync): counts per status and the listings of the chosen status, by default the ones LOSING to a competitor, biggest gap to win first, with our price, price to win, best competitor, configured minimum price and reading date. refresh=true first reads the listings with the oldest reading (rate limited, up to 60 per call). Never changes a price.',
                query: [
                    'status' => ['type' => 'string', 'enum' => ['losing', 'sharing_first_place', 'winning', 'no_data', 'all']],
                ],
            ),
            'GET ' . self::BASE . '/items/{itemId}/pricing-automation' => self::read(
                'Reads the Mercado Livre price automation of a listing: current rule, minimum and maximum price, and the rules available for the listing. has_automation=false means the listing has none yet.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
            'PUT ' . self::BASE . '/items/{itemId}/pricing-automation' => self::write(
                'Sets the minimum (and maximum) price of the Mercado Livre price automation of a listing: updates the existing automation (PUT) or creates it (POST) with the rule given or the one Mercado Livre offers (INT / INT_EXT). Nothing is sent when the range already matches. min_price must be > 0 and max_price > min_price (omitted max_price keeps the current maximum when it is above the minimum). The answer carries before and after, and the change is logged. Read GET /marketplace/integrations/mercadolivre/items/{itemId}/pricing-automation first.',
                fields: [
                    'min_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'max_price' => ['type' => 'number', 'exclusiveMinimum' => 0],
                    'rule_id' => ['type' => 'string', 'enum' => ['INT', 'INT_EXT'], 'description' => 'Optional; defaults to the current rule or the best one offered.'],
                ],
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
                required: ['min_price'],
            ),
            'DELETE ' . self::BASE . '/items/{itemId}/pricing-automation' => self::remove(
                'Removes the Mercado Livre price automation of a listing: the listing stops following the minimum/maximum range and keeps its current price. There is no manual pause: PAUSED is a state Mercado Livre sets on its own. Requires confirm=true. Nothing is sent when the listing has no automation. The answer carries before and after, and the change is logged. Read GET /marketplace/integrations/mercadolivre/items/{itemId}/pricing-automation first.',
                params: [
                    'itemId' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.', 'minLength' => 1],
                ],
            ),
        ];
    }
}
