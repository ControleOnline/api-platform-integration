<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

/**
 * Pure builder of Listings Items API (2021-08-01) payloads from ERP product data (api-platform-integration#613).
 *
 * Two shapes:
 * - "offer": the product (GTIN) already exists in the Amazon catalog, so only the seller offer is sent
 *   (requirements LISTING_OFFER_ONLY + merchant_suggested_asin): condition, price and quantity.
 * - "listing": a new catalog item (requirements LISTING): title, brand, description, images, GTIN and every
 *   attribute the product type requires. Attributes the ERP cannot fill are reported as issues, never invented.
 */
final class AmazonSpListingBuilder
{
    public const MODE_OFFER = 'offer';
    public const MODE_LISTING = 'listing';

    /** Attributes this builder fills in "listing" mode; a required attribute outside this list is reported as missing. */
    public const SUPPORTED_ATTRIBUTES = [
        'item_name', 'brand', 'product_description', 'main_product_image_locator', 'other_product_image_locator_1',
        'externally_assigned_product_identifier',
        'condition_type', 'purchasable_offer', 'fulfillment_availability', 'merchant_suggested_asin',
    ];

    /**
     * @param array{sku?: string, title?: string, description?: string, price?: float|int|null, quantity?: int|null,
     *     gtins?: list<string>, images?: list<string>, brand?: string, asin?: string|null, product_type?: string|null,
     *     required_attributes?: list<string>|null, currency?: string} $product
     * @return array{sku: string, mode: string, ready: bool, issues: list<string>, payload: array<string, mixed>|null}
     */
    public static function build(array $product, string $marketplaceId): array
    {
        $sku = trim((string) ($product['sku'] ?? ''));
        $issues = [];
        $price = (float) ($product['price'] ?? 0);
        $quantity = $product['quantity'] ?? null;
        if ($sku === '') {
            $issues[] = 'no_sku';
        }
        if ($price <= 0) {
            $issues[] = 'no_price';
        }
        if ($quantity === null) {
            $issues[] = 'no_stock_row';
        }
        $gtin = null;
        foreach ((array) ($product['gtins'] ?? []) as $code) {
            $gtin = self::gtin((string) $code);
            if ($gtin !== null) {
                break;
            }
        }
        $asin = trim((string) ($product['asin'] ?? ''));
        $mode = $asin !== '' ? self::MODE_OFFER : self::MODE_LISTING;
        if ($gtin === null) {
            $issues[] = 'no_valid_gtin';
        }

        $attributes = [
            'condition_type' => [['value' => 'new_new', 'marketplace_id' => $marketplaceId]],
            'purchasable_offer' => [[
                'marketplace_id' => $marketplaceId,
                'currency' => strtoupper((string) ($product['currency'] ?? 'BRL')),
                'our_price' => [['schedule' => [['value_with_tax' => round($price, 2)]]]],
            ]],
            'fulfillment_availability' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => max(0, (int) $quantity)]],
        ];

        if ($mode === self::MODE_OFFER) {
            $attributes['merchant_suggested_asin'] = [['value' => $asin, 'marketplace_id' => $marketplaceId]];
            $productType = trim((string) ($product['product_type'] ?? '')) ?: 'PRODUCT';
            $requirements = 'LISTING_OFFER_ONLY';
        } else {
            $productType = trim((string) ($product['product_type'] ?? ''));
            $requirements = 'LISTING';
            $issues = array_merge($issues, self::listingIssues($product, $productType));
            $title = trim((string) ($product['title'] ?? ''));
            $attributes['item_name'] = [['value' => $title, 'language_tag' => 'pt_BR', 'marketplace_id' => $marketplaceId]];
            $attributes['brand'] = [['value' => trim((string) ($product['brand'] ?? '')), 'language_tag' => 'pt_BR', 'marketplace_id' => $marketplaceId]];
            $attributes['product_description'] = [['value' => trim((string) ($product['description'] ?? '')), 'language_tag' => 'pt_BR', 'marketplace_id' => $marketplaceId]];
            $images = array_values(array_filter(array_map('trim', (array) ($product['images'] ?? []))));
            if ($images !== []) {
                $attributes['main_product_image_locator'] = [['media_location' => $images[0], 'marketplace_id' => $marketplaceId]];
                foreach (array_slice($images, 1, 8) as $index => $url) {
                    $attributes['other_product_image_locator_' . ($index + 1)] = [['media_location' => $url, 'marketplace_id' => $marketplaceId]];
                }
            }
            if ($gtin !== null) {
                $attributes['externally_assigned_product_identifier'] = [['type' => $gtin['type'], 'value' => $gtin['value'], 'marketplace_id' => $marketplaceId]];
            }
            foreach (self::missingRequired($product) as $name) {
                $issues[] = 'missing_attribute:' . $name;
            }
        }

        $issues = array_values(array_unique($issues));
        $ready = $issues === [];

        return [
            'sku' => $sku,
            'mode' => $mode,
            'ready' => $ready,
            'issues' => $issues,
            'payload' => $ready ? ['productType' => $productType, 'requirements' => $requirements, 'attributes' => $attributes] : null,
        ];
    }

    /** @return list<string> */
    private static function listingIssues(array $product, string $productType): array
    {
        $issues = [];
        if ($productType === '') {
            $issues[] = 'no_product_type';
        }
        foreach (['title' => 'no_title', 'description' => 'no_description', 'brand' => 'no_brand'] as $field => $code) {
            if (trim((string) ($product[$field] ?? '')) === '') {
                $issues[] = $code;
            }
        }
        if (array_filter(array_map('trim', (array) ($product['images'] ?? []))) === []) {
            $issues[] = 'no_public_image';
        }

        return $issues;
    }

    /**
     * Attributes the product type requires that this builder cannot fill (product type definition, when known).
     *
     * @return list<string>
     */
    private static function missingRequired(array $product): array
    {
        $required = $product['required_attributes'] ?? null;
        if (!is_array($required)) {
            return [];
        }

        return array_values(array_diff(array_map('strval', $required), self::SUPPORTED_ATTRIBUTES));
    }

    /**
     * Valid GTIN (8, 12, 13 or 14 digits with correct check digit) as Amazon identifier.
     *
     * @return array{type: string, value: string}|null
     */
    public static function gtin(string $code): ?array
    {
        $digits = preg_replace('/\D+/', '', $code) ?? '';
        $length = strlen($digits);
        if (!in_array($length, [8, 12, 13, 14], true)) {
            return null;
        }
        $sum = 0;
        for ($i = 0; $i < $length - 1; $i++) {
            $weight = (($length - 1 - $i) % 2 === 1) ? 3 : 1;
            $sum += (int) $digits[$i] * $weight;
        }
        if ((10 - $sum % 10) % 10 !== (int) $digits[$length - 1]) {
            return null;
        }

        return ['type' => match ($length) { 13 => 'ean', 12 => 'upc', default => 'gtin'}, 'value' => $digits];
    }
}
