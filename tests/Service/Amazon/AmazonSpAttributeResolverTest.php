<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Service\Amazon\AmazonSpAttributeResolver;
use ControleOnline\Service\Amazon\AmazonSpListingBuilder;
use PHPUnit\Framework\TestCase;

final class AmazonSpAttributeResolverTest extends TestCase
{
    private const PATH = [
        ['id' => 'MLB5672', 'name' => 'Acessórios para Veículos'],
        ['id' => 'MLB1747', 'name' => 'Ferramentas para Veículos'],
        ['id' => 'MLB269960', 'name' => 'Alicates'],
    ];

    public function testProductOverrideWinsOverEverything(): void
    {
        $type = AmazonSpAttributeResolver::productType('wrench', self::PATH, ['MLB269960' => 'PLIERS'], 'TOOLS');

        self::assertSame(['value' => 'WRENCH', 'source' => 'product'], $type);
    }

    public function testCompanyMapByCategoryIdOrNameWinsOverDefaults(): void
    {
        self::assertSame(['value' => 'MY_PLIERS', 'source' => 'company_map'], AmazonSpAttributeResolver::productType(null, self::PATH, ['mlb269960' => 'my_pliers']));
        self::assertSame(['value' => 'AUTO_ACCESSORY', 'source' => 'company_map'], AmazonSpAttributeResolver::productType(null, self::PATH, ['Ferramentas para veiculos' => 'AUTO_ACCESSORY']));
    }

    public function testCompanyMapLeafBeatsParentAndCanDisableACategory(): void
    {
        $map = ['MLB5672' => 'AUTO_ACCESSORY', 'MLB269960' => 'PLIERS'];
        self::assertSame('PLIERS', AmazonSpAttributeResolver::productType(null, self::PATH, $map)['value']);
        self::assertNull(AmazonSpAttributeResolver::productType(null, self::PATH, ['MLB269960' => '-'], 'TOOLS'));
    }

    public function testDefaultTableMatchesMercadoLivreCategoryNames(): void
    {
        self::assertSame(['value' => 'PLIERS', 'source' => 'default_table'], AmazonSpAttributeResolver::productType(null, self::PATH, []));
        self::assertSame('HEADPHONES', AmazonSpAttributeResolver::productType(null, [['id' => 'MLB1000', 'name' => 'Eletrônicos, Áudio e Vídeo'], ['id' => 'MLB196208', 'name' => 'Fones de Ouvido']], [])['value']);
        self::assertSame('CABLE_OR_ADAPTER', AmazonSpAttributeResolver::productType(null, [['id' => 'MLB1', 'name' => 'Cabos USB']], [])['value']);
        self::assertSame('HAND_TOOLS', AmazonSpAttributeResolver::productType(null, [['id' => 'MLB263532', 'name' => 'Ferramentas'], ['id' => 'MLB9', 'name' => 'Outros']], [])['value'], 'falls back to the parent');
    }

    public function testNothingMappedKeepsNoProductType(): void
    {
        $path = [['id' => 'MLB1', 'name' => 'Brinquedos e Hobbies']];
        self::assertNull(AmazonSpAttributeResolver::productType(null, $path, []));
        self::assertNull(AmazonSpAttributeResolver::productType('  ', [], ['MLB2' => 'X']));
        self::assertSame(['value' => 'TOY_FIGURE', 'source' => 'company_default'], AmazonSpAttributeResolver::productType(null, $path, [], 'toy_figure'));
    }

    public function testBrandOrderProductThenMercadoLivreThenCompanyDefault(): void
    {
        $ml = [['id' => 'MODEL', 'value_name' => 'X1'], ['id' => 'BRAND', 'value_name' => 'Tramontina']];
        self::assertSame(['value' => 'Gedore', 'source' => 'product'], AmazonSpAttributeResolver::brand('Gedore', $ml, 'Jagunços'));
        self::assertSame(['value' => 'Tramontina', 'source' => 'mercadolivre'], AmazonSpAttributeResolver::brand(null, $ml, 'Jagunços'));
        self::assertSame('Vonder', AmazonSpAttributeResolver::brand('', [['id' => 'BRAND', 'name' => 'Marca', 'value' => 'Vonder']], '')['value'], 'stored (normalized) ML attribute');
        self::assertSame(['value' => 'Jagunços', 'source' => 'company_default'], AmazonSpAttributeResolver::brand(null, [['id' => 'BRAND', 'value_name' => '']], 'Jagunços'));
        self::assertNull(AmazonSpAttributeResolver::brand(null, [], ''));
    }

    public function testMapConfigParsing(): void
    {
        self::assertSame(['MLB1' => 'PLIERS'], AmazonSpAttributeResolver::map('{"MLB1":"PLIERS"}'));
        self::assertSame(['MLB1' => 'PLIERS'], AmazonSpAttributeResolver::map(['MLB1' => 'PLIERS']));
        self::assertSame([], AmazonSpAttributeResolver::map(null));
        self::assertSame([], AmazonSpAttributeResolver::map('not json'));
    }

    public function testResolvedValuesClearTheBuilderBlockers(): void
    {
        $product = ['sku' => 'JAG-9', 'title' => 'Alicate', 'description' => 'Desc', 'price' => 30, 'quantity' => 2, 'gtins' => ['7891000100103'], 'images' => ['https://erp.example/files/1/download']];
        $blocked = AmazonSpListingBuilder::build($product, 'A2Q3Y263D00KWC');
        self::assertContains('no_product_type', $blocked['issues']);
        self::assertContains('no_brand', $blocked['issues']);

        $product['product_type'] = AmazonSpAttributeResolver::productType(null, self::PATH, [])['value'];
        $product['brand'] = AmazonSpAttributeResolver::brand(null, [['id' => 'BRAND', 'value_name' => 'Tramontina']])['value'];
        $built = AmazonSpListingBuilder::build($product, 'A2Q3Y263D00KWC');
        self::assertTrue($built['ready'], implode(',', $built['issues']));
        self::assertSame('PLIERS', $built['payload']['productType']);
        self::assertSame('Tramontina', $built['payload']['attributes']['brand'][0]['value']);
    }
}
