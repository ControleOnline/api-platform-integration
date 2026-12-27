<?php

namespace ControleOnline\Integration\Tests\Service\ProductAssistant;

use ControleOnline\Service\ProductAssistant\ProductAssistantRules;
use PHPUnit\Framework\TestCase;

/** Product assistant rules (app-community#2141, api-platform-integration#564). */
final class ProductAssistantRulesTest extends TestCase
{
    public function testButtonIsOffByDefaultAndEveryItemOn(): void
    {
        $settings = ProductAssistantRules::settingsFor(null, 'SERVICE');

        self::assertSame('SERVICE', $settings['app']);
        self::assertFalse($settings['enabled']);
        self::assertFalse($settings['can_close']);
        self::assertFalse($settings['overlay']);
        self::assertSame(array_keys(ProductAssistantRules::ITEMS), array_keys($settings['items']));
        foreach ($settings['items'] as $item => $row) {
            self::assertTrue($row['enabled'], $item);
            self::assertSame(ProductAssistantRules::ITEMS[$item], $row['tab'], $item);
        }
        self::assertSame('details', $settings['items']['suppliers']['tab']);
        self::assertSame('summary', $settings['items']['stock']['tab']);
    }

    public function testSettingsArePerApp(): void
    {
        $config = ['apps' => ['PPC' => ['enabled' => true, 'items' => ['suggestion' => ['enabled' => false], 'stock' => ['tab' => 'details']]]]];

        $ppc = ProductAssistantRules::settingsFor($config, 'PPC');
        self::assertTrue($ppc['enabled']);
        self::assertFalse($ppc['items']['suggestion']['enabled']);
        self::assertSame('details', $ppc['items']['stock']['tab']);
        self::assertTrue($ppc['items']['purchased']['enabled']);

        self::assertFalse(ProductAssistantRules::settingsFor($config, 'SERVICE')['enabled']);
    }

    public function testInvalidTabAndUnknownItemsAreDropped(): void
    {
        $config = ['apps' => ['PPC' => ['items' => ['stock' => ['tab' => 'elsewhere'], 'secret' => ['enabled' => true]]]]];

        $settings = ProductAssistantRules::settingsFor($config, 'PPC');
        self::assertSame('summary', $settings['items']['stock']['tab']);
        self::assertArrayNotHasKey('secret', $settings['items']);
    }

    public function testWithAppKeepsOtherApps(): void
    {
        $config = ['apps' => ['PPC' => ['enabled' => true]]];

        $saved = ProductAssistantRules::withApp($config, 'SERVICE', ['enabled' => true, 'can_close' => true, 'junk' => 1]);

        self::assertTrue($saved['apps']['PPC']['enabled']);
        self::assertTrue($saved['apps']['SERVICE']['enabled']);
        self::assertTrue($saved['apps']['SERVICE']['can_close']);
        self::assertArrayNotHasKey('junk', $saved['apps']['SERVICE']);
        self::assertArrayNotHasKey('app', $saved['apps']['SERVICE']);
    }

    public function testNormalizeApp(): void
    {
        self::assertSame('PPC', ProductAssistantRules::normalizeApp(' ppc '));
        self::assertSame('', ProductAssistantRules::normalizeApp('PPC; DROP'));
        self::assertSame('', ProductAssistantRules::normalizeApp(null));
    }

    public function testSuggestionBuysUpToMaximumWhenUnderMinimum(): void
    {
        // position = 3 + 1 - 2 + max(0, 4) = 6 < minimum 10 → buy up to 20: 14.
        $suggestion = ProductAssistantRules::suggestion(
            [['available' => 3, 'transit' => 1, 'reserved' => 2, 'purchases' => 0, 'minimum' => 10, 'maximum' => 20]],
            4
        );

        self::assertSame(14, $suggestion['quantity']);
        self::assertSame(6.0, $suggestion['position']);
        self::assertSame('below_minimum', $suggestion['reason']);
    }

    public function testSuggestionIsZeroWhenEnoughOrNoMinimum(): void
    {
        $enough = ProductAssistantRules::suggestion([['available' => 15, 'minimum' => 10, 'maximum' => 20]], 0);
        self::assertSame(0, $enough['quantity']);
        self::assertSame('enough', $enough['reason']);

        $noMinimum = ProductAssistantRules::suggestion([['available' => 0, 'minimum' => 0, 'maximum' => 0]], 0);
        self::assertSame(0, $noMinimum['quantity']);
        self::assertSame('no_minimum', $noMinimum['reason']);
    }

    public function testStockSumsOwnWarehousesAndListsTheFullApart(): void
    {
        $stock = ProductAssistantRules::stock([
            ['inventory_id' => 1, 'name' => 'Loja', 'available' => 5, 'reserved' => 1, 'transit' => 0, 'minimum' => 2, 'maximum' => 8, 'fulfillment' => false],
            ['inventory_id' => 2, 'name' => 'Depósito', 'available' => 10, 'reserved' => 0, 'transit' => 3, 'minimum' => 0, 'maximum' => 0, 'fulfillment' => false],
            ['inventory_id' => 3, 'name' => 'Full', 'available' => 40, 'fulfillment' => true],
        ]);

        self::assertSame(15.0, $stock['available']);
        self::assertSame(3.0, $stock['transit']);
        self::assertSame(2, $stock['minimum']);
        self::assertCount(3, $stock['by_inventory']);
        self::assertTrue($stock['by_inventory'][2]['fulfillment']);
    }
}
