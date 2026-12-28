<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Shopee;

use ControleOnline\Service\Shopee\ShopeeFees;
use ControleOnline\Service\Shopee\ShopeeListingRules;
use PHPUnit\Framework\TestCase;

final class ShopeeListingRulesTest extends TestCase
{
    public function testPhysicalConvertsUnitsAndRoundsSizeUp(): void
    {
        $physical = ShopeeListingRules::physical([
            ['id' => 'SELLER_PACKAGE_WEIGHT', 'value_struct' => ['number' => 250, 'unit' => 'g']],
            ['id' => 'SELLER_PACKAGE_LENGTH', 'value_struct' => ['number' => 215, 'unit' => 'mm']],
            ['id' => 'SELLER_PACKAGE_WIDTH', 'value_name' => '10,2 cm'],
            ['id' => 'PACKAGE_HEIGHT', 'value_struct' => ['number' => 0.05, 'unit' => 'm']],
        ]);

        self::assertSame(['weight' => 0.25, 'length' => 22, 'width' => 11, 'height' => 5], $physical);
    }

    public function testPhysicalIsNullWhenAnyMeasureIsMissingOrUnknownUnit(): void
    {
        self::assertNull(ShopeeListingRules::physical([['id' => 'SELLER_PACKAGE_WEIGHT', 'value_struct' => ['number' => 1, 'unit' => 'kg']]]));
        self::assertNull(ShopeeListingRules::physical([
            ['id' => 'SELLER_PACKAGE_WEIGHT', 'value_struct' => ['number' => 1, 'unit' => 'kg']],
            ['id' => 'SELLER_PACKAGE_LENGTH', 'value_struct' => ['number' => 1, 'unit' => 'parsec']],
            ['id' => 'SELLER_PACKAGE_WIDTH', 'value_struct' => ['number' => 1, 'unit' => 'cm']],
            ['id' => 'SELLER_PACKAGE_HEIGHT', 'value_struct' => ['number' => 1, 'unit' => 'cm']],
        ]));
    }

    public function testTitleAndDescriptionRespectShopeeLimits(): void
    {
        self::assertLessThanOrEqual(120, mb_strlen(ShopeeListingRules::title(str_repeat('á ', 100))));
        self::assertSame('Jogo de chave', ShopeeListingRules::title("  Jogo   de\nchave "));
        self::assertLessThanOrEqual(3000, mb_strlen(ShopeeListingRules::description(str_repeat('palavra ', 800), 't')));
        self::assertStringContainsString('Chave Torx', ShopeeListingRules::description('curto', 'Chave Torx'));
        self::assertStringNotContainsString('<b>', ShopeeListingRules::description('<b>Texto longo o bastante para valer</b>', 't'));
    }

    public function testAttributesMatchByNormalizedNameAndReportMissingMandatory(): void
    {
        $result = ShopeeListingRules::attributes([
            ['attribute_id' => 1, 'original_attribute_name' => 'Marca', 'is_mandatory' => true, 'input_type' => 'DROP_DOWN',
                'attribute_value_list' => [['value_id' => 55, 'original_value_name' => 'Tramontina']]],
            ['attribute_id' => 2, 'original_attribute_name' => 'Cor', 'is_mandatory' => true, 'input_type' => 'COMBO_BOX', 'attribute_value_list' => []],
            ['attribute_id' => 3, 'original_attribute_name' => 'Material', 'is_mandatory' => true, 'input_type' => 'DROP_DOWN',
                'attribute_value_list' => [['value_id' => 9, 'original_value_name' => 'Aço']]],
            ['attribute_id' => 4, 'original_attribute_name' => 'Modelo', 'is_mandatory' => false],
        ], [
            ['id' => 'BRAND', 'name' => 'Marca', 'value_name' => 'tramontina'],
            ['id' => 'COLOR', 'name' => 'Cor', 'value_name' => 'Preto'],
            ['id' => 'MATERIAL', 'name' => 'Material', 'value_name' => 'Plástico'],
        ]);

        self::assertSame([
            ['attribute_id' => 1, 'attribute_value_list' => [['value_id' => 55, 'original_value_name' => 'Tramontina']]],
            ['attribute_id' => 2, 'attribute_value_list' => [['value_id' => 0, 'original_value_name' => 'Preto']]],
        ], $result['list']);
        self::assertSame(['Material'], $result['missing']);
    }

    public function testAddItemBuildsPayloadAndBlocksWithoutChannelOrBrand(): void
    {
        $source = ['sku' => 'SKU-1', 'title' => 'Chave Torx', 'description' => 'Descrição longa o suficiente', 'price' => 25.855, 'stock' => 7,
            'ml_attributes' => [['id' => 'BRAND', 'name' => 'Marca', 'value_name' => 'Acme'], ['id' => 'NCM', 'value_name' => '8204.11.00']]];
        $physical = ['weight' => 0.25, 'length' => 22, 'width' => 11, 'height' => 5];
        $shopee = ['category_id' => 100, 'attributes' => [], 'brands' => [['brand_id' => 7, 'original_brand_name' => 'Acme']], 'brand_mandatory' => true,
            'channels' => [['logistics_channel_id' => 90001, 'enabled' => true], ['logistics_channel_id' => 90002, 'enabled' => false]]];

        $built = ShopeeListingRules::addItem($source, $shopee, $physical, ['img1']);

        self::assertSame([], $built['blocked']);
        self::assertSame('SKU-1', $built['payload']['item_sku']);
        self::assertSame(25.86, $built['payload']['original_price']);
        self::assertSame(7, $built['payload']['normal_stock']);
        self::assertSame([['logistic_id' => 90001, 'enabled' => true]], $built['payload']['logistic_info']);
        self::assertSame(['brand_id' => 7, 'original_brand_name' => 'Acme'], $built['payload']['brand']);
        self::assertSame(['ncm' => '82041100'], $built['payload']['tax_info']);
        self::assertSame(['package_length' => 22, 'package_width' => 11, 'package_height' => 5], $built['payload']['dimension']);

        $blocked = ShopeeListingRules::addItem($source, ['brands' => [], 'channels' => []] + $shopee, $physical, ['img1']);
        self::assertContains('missing_brand', $blocked['blocked']);
        self::assertContains('no_logistics_channel_enabled', $blocked['blocked']);
    }

    public function testFeesFollowTheTierTable(): void
    {
        self::assertSame(9.5, ShopeeFees::fee(25.0));
        self::assertSame(27.2, ShopeeFees::fee(80.0));
        self::assertSame(34.0, ShopeeFees::fee(100.0));
        self::assertSame(54.0, ShopeeFees::fee(200.0));
        self::assertSame(146.0, ShopeeFees::net(200.0));
    }
}
