<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Service\Amazon\AmazonSpListingBuilder;
use ControleOnline\Service\Amazon\AmazonSpStockSource;
use PHPUnit\Framework\TestCase;

final class AmazonSpListingBuilderTest extends TestCase
{
    private const MARKETPLACE = 'A2Q3Y263D00KWC';

    public function testGtinChecksDigitsAndTypes(): void
    {
        self::assertSame(['type' => 'ean', 'value' => '7891000100103'], AmazonSpListingBuilder::gtin('7891000100103'));
        self::assertSame(['type' => 'upc', 'value' => '036000291452'], AmazonSpListingBuilder::gtin('0360-0029-1452'));
        self::assertNull(AmazonSpListingBuilder::gtin('7891000100104'), 'wrong check digit');
        self::assertNull(AmazonSpListingBuilder::gtin('12345'), 'wrong length');
    }

    public function testOfferOnlyForAsinFoundByGtin(): void
    {
        $built = AmazonSpListingBuilder::build([
            'sku' => 'JAG-1', 'price' => 49.9, 'quantity' => 7, 'gtins' => ['7891000100103'], 'asin' => 'B000TEST01',
        ], self::MARKETPLACE);

        self::assertTrue($built['ready']);
        self::assertSame('offer', $built['mode']);
        self::assertSame('LISTING_OFFER_ONLY', $built['payload']['requirements']);
        $attributes = $built['payload']['attributes'];
        self::assertSame('B000TEST01', $attributes['merchant_suggested_asin'][0]['value']);
        self::assertSame(7, $attributes['fulfillment_availability'][0]['quantity']);
        self::assertSame(49.9, $attributes['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']);
        self::assertSame('new_new', $attributes['condition_type'][0]['value']);
    }

    public function testNewListingNeedsTitleBrandImageProductTypeAndGtin(): void
    {
        $built = AmazonSpListingBuilder::build(['sku' => 'JAG-2', 'price' => 10, 'quantity' => 1], self::MARKETPLACE);

        self::assertFalse($built['ready']);
        self::assertNull($built['payload']);
        foreach (['no_valid_gtin', 'no_product_type', 'no_title', 'no_description', 'no_brand', 'no_public_image'] as $issue) {
            self::assertContains($issue, $built['issues']);
        }
    }

    public function testNewListingReportsRequiredAttributesTheErpCannotFill(): void
    {
        $product = [
            'sku' => 'JAG-3', 'title' => 'Boneco', 'description' => 'Desc', 'brand' => 'Marca', 'price' => 20, 'quantity' => 3,
            'gtins' => ['7891000100103'], 'images' => ['https://erp.example/files/1/download', 'https://erp.example/files/2/download'],
            'product_type' => 'TOY_FIGURE',
            'required_attributes' => ['item_name', 'brand', 'country_of_origin', 'supplier_declared_dg_hz_regulation'],
        ];

        $blocked = AmazonSpListingBuilder::build($product, self::MARKETPLACE);
        self::assertFalse($blocked['ready']);
        self::assertSame(['missing_attribute:country_of_origin', 'missing_attribute:supplier_declared_dg_hz_regulation'], $blocked['issues']);

        $product['required_attributes'] = ['item_name', 'brand', 'main_product_image_locator'];
        $ready = AmazonSpListingBuilder::build($product, self::MARKETPLACE);
        self::assertTrue($ready['ready']);
        self::assertSame('LISTING', $ready['payload']['requirements']);
        self::assertSame('TOY_FIGURE', $ready['payload']['productType']);
        self::assertSame('ean', $ready['payload']['attributes']['externally_assigned_product_identifier'][0]['type']);
        self::assertSame('https://erp.example/files/2/download', $ready['payload']['attributes']['other_product_image_locator_1'][0]['media_location']);
    }

    public function testMissingPriceAndStockRowBlock(): void
    {
        $built = AmazonSpListingBuilder::build(['sku' => 'X', 'price' => 0, 'quantity' => null, 'gtins' => ['7891000100103'], 'asin' => 'B000TEST01'], self::MARKETPLACE);

        self::assertFalse($built['ready']);
        self::assertSame(['no_price', 'no_stock_row'], $built['issues']);
    }

    public function testStockMovesOnceAndRestoresOnceInTheSameWarehouse(): void
    {
        self::assertSame('out', AmazonSpStockSource::decideMove('Unshipped', 18, 0, false));
        self::assertSame('out', AmazonSpStockSource::decideMove('Shipped', 18, 0, false));
        self::assertNull(AmazonSpStockSource::decideMove('Pending', 18, 0, false), 'payment not confirmed yet');
        self::assertNull(AmazonSpStockSource::decideMove('Canceled', 18, 0, false), 'never left the warehouse');
        self::assertNull(AmazonSpStockSource::decideMove('Unshipped', 0, 0, false), 'no warehouse configured');
        self::assertNull(AmazonSpStockSource::decideMove('Shipped', 18, 18, false), 'already taken out');
        self::assertSame('restore', AmazonSpStockSource::decideMove('Canceled', 18, 18, false));
        self::assertNull(AmazonSpStockSource::decideMove('Canceled', 18, 18, true), 'already restored');
    }
}
