<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreListingsApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Listing variations, pictures, attributes, quality, infractions, listing type, visits and batch (api-platform-integration#435). Mercado Livre is mocked. */
final class MercadoLivreListingsApiTest extends TestCase
{
    private const SELLER = '419059118';
    private const ITEM = 'MLB1234567890';

    private MercadoLivreClient&MockObject $client;
    private MercadoLivreListingsApi $api;
    private People $provider;
    /** @var list<array{string, string, array, mixed}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreListingsApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivreListingsApi($this->client, $logger);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** @param array<string, list<array{int, mixed}>|array{int, mixed}> $routes answers by "METHOD path"; several entries are consumed in order (the last repeats) */
    private function route(array $routes): void
    {
        $this->client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q, ?array $j, $prov = null, array $h = []) use (&$routes): array {
            $this->calls[] = [$m, $p, $q, $j];
            $key = $m . ' ' . $p;
            if (!isset($routes[$key])) {
                return ['status' => 404, 'body' => ['message' => 'no route ' . $key]];
            }
            $r = $routes[$key];
            if (isset($r[0]) && is_array($r[0])) {
                $one = count($r) > 1 ? array_shift($routes[$key]) : $r[0];
            } else {
                $one = $r;
            }

            return ['status' => $one[0], 'body' => $one[1]];
        });
    }

    private function sent(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method));
    }

    private static function item(array $extra = []): array
    {
        return $extra + [
            'id' => self::ITEM, 'seller_id' => (int) self::SELLER, 'title' => 'Capa de celular', 'status' => 'active', 'sub_status' => [], 'category_id' => 'MLB1', 'listing_type_id' => 'gold_special', 'price' => 50, 'available_quantity' => 7, 'sold_quantity' => 3,
            'pictures' => [['id' => 'PIC01', 'secure_url' => 'https://http2.mlstatic.com/p1.jpg', 'size' => '500x500'], ['id' => 'PIC02', 'secure_url' => 'https://http2.mlstatic.com/p2.jpg'], ['id' => 'PIC03', 'secure_url' => 'https://http2.mlstatic.com/p3.jpg']],
            'variations' => [
                ['id' => 111, 'price' => 50, 'available_quantity' => 5, 'sold_quantity' => 2, 'picture_ids' => ['PIC01'], 'attribute_combinations' => [['id' => 'COLOR', 'name' => 'Cor', 'value_id' => '52005', 'value_name' => 'Preto']]],
                ['id' => 222, 'price' => 50, 'available_quantity' => 0, 'sold_quantity' => 0, 'picture_ids' => ['PIC02'], 'attribute_combinations' => [['id' => 'COLOR', 'name' => 'Cor', 'value_id' => '52035', 'value_name' => 'Azul']]],
            ],
            'attributes' => [['id' => 'BRAND', 'name' => 'Marca', 'value_id' => '1', 'value_name' => 'X'], ['id' => 'MODEL', 'name' => 'Modelo', 'value_id' => null, 'value_name' => null]],
        ];
    }

    private function ok(array $routes = []): void
    {
        $this->route($routes + ['GET /items/' . self::ITEM => [200, self::item()], 'GET /categories/MLB1' => [200, ['settings' => ['max_pictures_per_item' => 12]]]]);
    }

    public function testVariationsAreNormalizedWithTotals(): void
    {
        $this->ok();
        $r = $this->api->getVariations($this->provider, self::SELLER, self::ITEM);
        self::assertTrue($r['success']);
        self::assertSame(['COLOR'], $r['varies_by']);
        self::assertSame(2, $r['count']);
        self::assertSame(5, $r['totals']['available_quantity']);
        self::assertSame('111', $r['variations'][0]['id']);
    }

    public function testListingOfAnotherSellerIsNotFound(): void
    {
        $this->route(['GET /items/' . self::ITEM => [200, self::item(['seller_id' => 999])]]);
        $r = $this->api->getListing($this->provider, self::SELLER, self::ITEM);
        self::assertFalse($r['success']);
        self::assertSame('item_not_found', $r['error']);
        self::assertSame('invalid_item_id', $this->api->getListing($this->provider, self::SELLER, 'abc')['error']);
    }

    public function testPicturesShowMaxAndUsage(): void
    {
        $this->ok();
        $r = $this->api->getPictures($this->provider, self::SELLER, self::ITEM);
        self::assertSame(12, $r['max_pictures']);
        self::assertSame(['111'], $r['pictures'][0]['used_by_variations']);
        self::assertSame([], $r['pictures'][2]['used_by_variations']);
    }

    public function testAttributesListMissingRequired(): void
    {
        $this->client->method('getCategoryAttributes')->willReturn([
            ['id' => 'BRAND', 'name' => 'Marca', 'tags' => ['required' => true]],
            ['id' => 'MODEL', 'name' => 'Modelo', 'tags' => ['required' => true]],
            ['id' => 'COLOR', 'name' => 'Cor', 'tags' => ['required' => true, 'allow_variations' => true]],
            ['id' => 'GTIN', 'name' => 'GTIN', 'tags' => ['conditional_required' => true]],
        ]);
        $this->ok();
        $r = $this->api->getAttributes($this->provider, self::SELLER, self::ITEM);
        self::assertSame(['MODEL'], array_column($r['missing_required'], 'id'));
        self::assertSame(['GTIN'], array_column($r['missing_conditionally_required'], 'id'));
    }

    public function testQualityListsPendingActionsAndHandlesNoData(): void
    {
        $perf = ['entity_type' => 'ITEM', 'score' => 69, 'level' => 'Good', 'buckets' => [['key' => 'PICTURES', 'status' => 'PENDING', 'score' => 33.33, 'variables' => [['key' => 'PICTURES', 'rules' => [
            ['key' => 'PICTURES_QUANTITY_MIN', 'status' => 'PENDING', 'progress' => 0.33, 'mode' => 'OPPORTUNITY', 'wordings' => ['title' => 'Agregue fotos', 'label' => 'Agregar fotos']],
            ['key' => 'X', 'status' => 'COMPLETED']]]]]]];
        $this->ok(['GET /item/' . self::ITEM . '/performance' => [200, $perf]]);
        $r = $this->api->getQuality($this->provider, self::SELLER, self::ITEM);
        self::assertTrue($r['available']);
        self::assertSame(69, $r['score']);
        self::assertSame(1, $r['pending_actions_count']);
        self::assertSame('PICTURES_QUANTITY_MIN', $r['pending_actions'][0]['rule']);
    }

    public function testQualityWithoutDataIsNotAnError(): void
    {
        $this->ok();
        $r = $this->api->getQuality($this->provider, self::SELLER, self::ITEM);
        self::assertTrue($r['success']);
        self::assertFalse($r['available']);
    }

    public function testInfractionsNullMeansEmptyAndValidatesDates(): void
    {
        $this->route(['GET /moderations/infractions/' . self::SELLER => [200, ['infractions' => null, 'paging' => ['total' => 0, 'limit' => 20, 'offset' => 0]]]]);
        $r = $this->api->getInfractions($this->provider, self::SELLER, self::ITEM, '2026-01-01');
        self::assertSame([], $r['infractions']);
        self::assertSame(self::ITEM, $this->calls[0][2]['related_item_id']);
        self::assertSame('PT', $this->calls[0][2]['language']);
        self::assertSame('invalid_date', $this->api->getInfractions($this->provider, self::SELLER, null, '2026-13-40')['error']);
    }

    public function testInfractionsReduceFields(): void
    {
        $this->route(['GET /moderations/infractions/' . self::SELLER => [200, ['infractions' => [['id' => '1', 'related_item_id' => self::ITEM, 'element_type' => 'ITM', 'filter_subgroup' => 'PQT', 'reason' => 'Foto', 'remedy' => '<b>Corrija</b>', 'user_id' => '1']], 'paging' => ['total' => 1, 'limit' => 20, 'offset' => 0]]]]);
        $r = $this->api->getInfractions($this->provider, self::SELLER);
        self::assertSame('PQT', $r['infractions'][0]['filter_subgroup']);
        self::assertSame('Corrija', $r['infractions'][0]['remedy']);
        self::assertArrayNotHasKey('user_id', $r['infractions'][0]);
    }

    public function testModerationAbsentAndPresent(): void
    {
        $this->ok();
        self::assertFalse($this->api->getModeration($this->provider, self::SELLER, self::ITEM)['moderated']);
        $this->setUp();
        $this->ok(['GET /moderations/last_moderation/' . self::ITEM . '-ITM' => [200, [['name' => 'POOR_QUALITY_THUMBNAIL', 'id' => '9', 'wordings' => [['type' => 'REMEDY', 'value' => 'Corrija'], ['type' => 'REASON', 'value' => 'Pausado']], 'evidences' => [['section_name' => 'pictures', 'text_matched' => 'PIC01']]]]]]);
        $r = $this->api->getModeration($this->provider, self::SELLER, self::ITEM);
        self::assertTrue($r['moderated']);
        self::assertSame('Pausado', $r['moderations'][0]['reason']);
    }

    public function testListingTypesAndVisits(): void
    {
        $this->ok([
            'GET /items/' . self::ITEM . '/available_upgrades' => [200, [['id' => 'gold_pro', 'name' => 'Premium']]],
            'GET /items/' . self::ITEM . '/available_downgrades' => [200, []],
            'GET /items/' . self::ITEM . '/visits/time_window' => [200, ['date_from' => 'a', 'date_to' => 'b', 'total_visits' => 26, 'results' => [['date' => 'a', 'total' => 16], ['date' => 'b', 'total' => 10]]]],
            'GET /visits/items' => [200, [self::ITEM => 552]],
        ]);
        $t = $this->api->getListingTypes($this->provider, self::SELLER, self::ITEM);
        self::assertSame('gold_special', $t['listing_type_id']);
        self::assertSame('gold_pro', $t['upgrades'][0]['id']);
        $v = $this->api->getVisits($this->provider, self::SELLER, self::ITEM, 999);
        self::assertSame(26, $v['window_visits']);
        self::assertSame(552, $v['lifetime_visits']);
        $call = array_values(array_filter($this->calls, static fn (array $c): bool => str_contains($c[1], 'time_window')))[0];
        self::assertSame(150, $call[2]['last']);
    }

    public function testBatchFiltersOtherSellersAndLimits(): void
    {
        $this->route(['GET /items' => [200, [['code' => 200, 'body' => self::item()], ['code' => 200, 'body' => self::item(['id' => 'MLB999999999', 'seller_id' => 5])], ['code' => 404, 'body' => ['message' => 'x']]]], 'GET /visits/items' => [200, [self::ITEM => 10]]]);
        $r = $this->api->getBatch($this->provider, self::SELLER, [self::ITEM, 'MLB999999999', 'MLB111111111'], ['visits']);
        self::assertCount(1, $r['listings']);
        self::assertSame(['MLB999999999', 'MLB111111111'], $r['not_found']);
        self::assertSame(10, $r['listings'][0]['lifetime_visits']);
        self::assertSame(2, $r['listings'][0]['variations_count']);
        self::assertSame('invalid_item_ids', $this->api->getBatch($this->provider, self::SELLER, array_map(static fn (int $i): string => 'MLB' . (100000000 + $i), range(1, 21)))['error']);
        self::assertSame('invalid_include', $this->api->getBatch($this->provider, self::SELLER, [self::ITEM], ['x'])['error']);
    }

    public function testAddPictureValidatesAndReportsBeforeAfter(): void
    {
        $after = self::item(['pictures' => array_merge(self::item()['pictures'], [['id' => 'PIC04']])]);
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $after]], 'POST /items/' . self::ITEM . '/pictures' => [201, ['id' => 'PIC04']]]);
        self::assertSame('invalid_picture', $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'ftp://x/a.jpg')['error']);
        self::assertSame('invalid_picture', $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://u:p@x/a.jpg')['error']);
        self::assertSame('invalid_picture', $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://x/a.jpg', 'PIC09')['error']);
        $r = $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://cdn.example.com/a.jpg');
        self::assertTrue($r['changed']);
        self::assertSame(['PIC01', 'PIC02', 'PIC03'], $r['before']['pictures']);
        self::assertCount(4, $r['after']['pictures']);
        self::assertSame(['source' => 'https://cdn.example.com/a.jpg'], $this->sent('POST')[0][3]);
        if (class_exists(AbstractLogger::class)) {
            self::assertStringContainsString('add_picture changed', $this->logs[0][0] ?? '');
            self::assertStringNotContainsString('cdn.example.com', json_encode($this->logs));
        }
    }

    public function testAddPictureRefusedAtCategoryMax(): void
    {
        $this->ok(['GET /categories/MLB1' => [200, ['settings' => ['max_pictures_per_item' => 3]]]]);
        self::assertSame('max_pictures_reached', $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://cdn.example.com/a.jpg')['error']);
        self::assertSame([], $this->sent('POST'));
    }

    public function testRemovePictureRules(): void
    {
        $this->ok();
        self::assertSame('picture_in_use_by_variation', $this->api->removePicture($this->provider, self::SELLER, self::ITEM, 'PIC01')['error']);
        self::assertSame('picture_not_found', $this->api->removePicture($this->provider, self::SELLER, self::ITEM, 'ZZZZZ')['error']);
        self::assertSame([], $this->sent('PUT'));
    }

    public function testNeverRemovesTheLastPicture(): void
    {
        $this->route(['GET /items/' . self::ITEM => [200, self::item(['pictures' => [['id' => 'PIC01']], 'variations' => []])]]);
        $r = $this->api->removePicture($this->provider, self::SELLER, self::ITEM, 'PIC01');
        self::assertSame('last_picture', $r['error']);
        self::assertSame([], $this->sent('PUT'));
    }

    public function testRemovePictureSendsOnlyTheRemaining(): void
    {
        $after = self::item(['pictures' => [['id' => 'PIC01'], ['id' => 'PIC02']]]);
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $after]], 'PUT /items/' . self::ITEM => [200, []]]);
        $r = $this->api->removePicture($this->provider, self::SELLER, self::ITEM, 'PIC03');
        self::assertTrue($r['changed']);
        self::assertSame(['pictures' => [['id' => 'PIC01'], ['id' => 'PIC02']]], $this->sent('PUT')[0][3]);
    }

    public function testReorderRequiresSameSet(): void
    {
        $this->ok(['PUT /items/' . self::ITEM => [200, []]]);
        self::assertSame('picture_ids_mismatch', $this->api->reorderPictures($this->provider, self::SELLER, self::ITEM, ['PIC01', 'PIC02'])['error']);
        self::assertSame('picture_ids_mismatch', $this->api->reorderPictures($this->provider, self::SELLER, self::ITEM, ['PIC01', 'PIC02', 'PIC09'])['error']);
        self::assertFalse($this->api->reorderPictures($this->provider, self::SELLER, self::ITEM, ['PIC01', 'PIC02', 'PIC03'])['changed']);
        self::assertSame([], $this->sent('PUT'));
    }

    public function testReorderPictures(): void
    {
        $after = self::item(['pictures' => [['id' => 'PIC03'], ['id' => 'PIC01'], ['id' => 'PIC02']]]);
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $after]], 'PUT /items/' . self::ITEM => [200, []]]);
        $r = $this->api->reorderPictures($this->provider, self::SELLER, self::ITEM, ['PIC03', 'PIC01', 'PIC02']);
        self::assertTrue($r['changed']);
        self::assertSame(['PIC03', 'PIC01', 'PIC02'], $r['after']['pictures']);
    }

    public function testAddVariationRules(): void
    {
        $this->ok();
        $base = ['attribute_combinations' => [['id' => 'COLOR', 'value_id' => '52999']], 'price' => 60, 'available_quantity' => 4, 'picture_ids' => ['PIC03']];
        self::assertSame('duplicate_variation', $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['attribute_combinations' => [['id' => 'COLOR', 'value_name' => 'preto']]] + $base)['error'] ?? '');
        self::assertSame('duplicate_variation', $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['attribute_combinations' => [['id' => 'COLOR', 'value_id' => '52005']]] + $base)['error']);
        self::assertSame('attribute_mismatch', $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['attribute_combinations' => [['id' => 'SIZE', 'value_name' => 'G']]] + $base)['error']);
        self::assertSame('invalid_price', $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['price' => 0] + $base)['error']);
        self::assertSame('invalid_picture_ids', $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['picture_ids' => []] + $base)['error']);
        self::assertSame([], $this->sent('POST'));
    }

    public function testAddVariationRefusedWithoutVariations(): void
    {
        $this->route(['GET /items/' . self::ITEM => [200, self::item(['variations' => []])]]);
        $r = $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['attribute_combinations' => [['id' => 'COLOR', 'value_id' => '1']], 'price' => 10, 'available_quantity' => 1, 'picture_ids' => ['PIC01']]);
        self::assertSame('item_without_variations', $r['error']);
    }

    public function testAddVariationSends(): void
    {
        $afterItem = self::item();
        $afterItem['variations'][] = ['id' => 333, 'price' => 60, 'available_quantity' => 4, 'sold_quantity' => 0, 'picture_ids' => ['PIC03'], 'attribute_combinations' => [['id' => 'COLOR', 'value_id' => '52999', 'value_name' => 'Verde']]];
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $afterItem]], 'POST /items/' . self::ITEM . '/variations' => [200, []]]);
        $r = $this->api->addVariation($this->provider, self::SELLER, self::ITEM, ['attribute_combinations' => [['id' => 'COLOR', 'value_id' => '52999']], 'price' => 60, 'available_quantity' => 4, 'picture_ids' => ['PIC03'], 'seller_custom_field' => ' SKU-9 ']);
        self::assertTrue($r['changed']);
        self::assertCount(3, $r['after']['variations']);
        self::assertSame('SKU-9', $this->sent('POST')[0][3]['seller_custom_field']);
    }

    public function testUpdateVariationSendsEveryIdAndKeepsOthers(): void
    {
        $afterItem = self::item();
        $afterItem['variations'][1]['price'] = 55;
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $afterItem]], 'PUT /items/' . self::ITEM => [200, []]]);
        $r = $this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '222', ['price' => 55]);
        self::assertTrue($r['changed']);
        self::assertSame(['variations' => [['id' => 111], ['id' => 222, 'price' => 55]]], $this->sent('PUT')[0][3]);
        self::assertSame(55, $r['after']['variations'][1]['price']);
    }

    public function testUpdateVariationBigPriceJumpNeedsConfirm(): void
    {
        $this->ok(['PUT /items/' . self::ITEM => [200, []]]);
        $r = $this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '222', ['price' => 5]);
        self::assertSame('confirmation_required', $r['error']);
        self::assertSame([], $this->sent('PUT'));
        self::assertSame('variation_not_found', $this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '999', ['price' => 51])['error']);
        self::assertSame('nothing_to_change', $this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '222', [])['error']);
        self::assertSame('invalid_available_quantity', $this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '222', ['available_quantity' => -1])['error']);
        self::assertFalse($this->api->updateVariation($this->provider, self::SELLER, self::ITEM, '222', ['price' => 50])['changed']);
    }

    public function testRemoveVariationRules(): void
    {
        $this->ok(['DELETE /items/' . self::ITEM . '/variations/111' => [200, []], 'DELETE /items/' . self::ITEM . '/variations/222' => [200, []]]);
        $r = $this->api->removeVariation($this->provider, self::SELLER, self::ITEM, '111');
        self::assertSame('confirmation_required', $r['error']);
        self::assertSame([], $this->sent('DELETE'));
    }

    public function testNeverRemovesTheLastVariation(): void
    {
        $one = self::item();
        $one['variations'] = [$one['variations'][1]];
        $this->route(['GET /items/' . self::ITEM => [200, $one], 'DELETE /items/' . self::ITEM . '/variations/222' => [200, []]]);
        self::assertSame('last_variation', $this->api->removeVariation($this->provider, self::SELLER, self::ITEM, '222', true)['error']);
        self::assertSame([], $this->sent('DELETE'));
    }

    public function testRemoveVariationWithoutStockOrSalesAndWithConfirm(): void
    {
        $afterItem = self::item();
        array_pop($afterItem['variations']);
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $afterItem]], 'DELETE /items/' . self::ITEM . '/variations/222' => [200, []]]);
        $r = $this->api->removeVariation($this->provider, self::SELLER, self::ITEM, '222');
        self::assertTrue($r['changed']);
        self::assertCount(1, $r['after']['variations']);
        self::assertCount(1, $this->sent('DELETE'));
    }

    public function testRemoveVariationWithSalesAcceptsConfirm(): void
    {
        $afterItem = self::item();
        array_shift($afterItem['variations']);
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $afterItem]], 'DELETE /items/' . self::ITEM . '/variations/111' => [200, []]]);
        self::assertTrue($this->api->removeVariation($this->provider, self::SELLER, self::ITEM, '111', true)['changed']);
    }

    public function testSetAttributes(): void
    {
        $afterItem = self::item();
        $afterItem['attributes'][1] = ['id' => 'MODEL', 'value_id' => null, 'value_name' => 'Z10'];
        $this->ok(['GET /items/' . self::ITEM => [[200, self::item()], [200, $afterItem]], 'PUT /items/' . self::ITEM => [200, []]]);
        $r = $this->api->setAttributes($this->provider, self::SELLER, self::ITEM, [['id' => 'MODEL', 'value_name' => ' Z10 ']]);
        self::assertTrue($r['success']);
        self::assertNull($r['before']['attributes']['MODEL']['value_name']);
        self::assertSame('Z10', $r['after']['attributes']['MODEL']['value_name']);
        self::assertSame(['attributes' => [['id' => 'MODEL', 'value_name' => 'Z10']]], $this->sent('PUT')[0][3]);
    }

    public function testSetAttributesValidationAndClearNeedsConfirm(): void
    {
        $this->ok(['PUT /items/' . self::ITEM => [200, []]]);
        self::assertSame('invalid_attributes', $this->api->setAttributes($this->provider, self::SELLER, self::ITEM, [])['error']);
        self::assertSame('invalid_attributes', $this->api->setAttributes($this->provider, self::SELLER, self::ITEM, [['id' => 'brand', 'value_name' => 'x']])['error']);
        self::assertSame('invalid_attributes', $this->api->setAttributes($this->provider, self::SELLER, self::ITEM, [['id' => 'BRAND']])['error']);
        self::assertSame('confirmation_required', $this->api->setAttributes($this->provider, self::SELLER, self::ITEM, [['id' => 'BRAND', 'value_name' => null]])['error']);
        self::assertSame([], $this->sent('PUT'));
    }

    public function testChangeListingTypeNeedsAllowedTypeAndConfirm(): void
    {
        $afterItem = self::item(['listing_type_id' => 'gold_pro']);
        $this->ok([
            'GET /items/' . self::ITEM => [[200, self::item()], [200, self::item()], [200, self::item()], [200, self::item()], [200, $afterItem]],
            'GET /items/' . self::ITEM . '/available_upgrades' => [200, [['id' => 'gold_pro']]],
            'GET /items/' . self::ITEM . '/available_downgrades' => [200, []],
            'POST /items/' . self::ITEM . '/listing_type' => [200, []],
        ]);
        self::assertSame('listing_type_not_available', $this->api->changeListingType($this->provider, self::SELLER, self::ITEM, 'free', true)['error']);
        self::assertSame('confirmation_required', $this->api->changeListingType($this->provider, self::SELLER, self::ITEM, 'gold_pro')['error']);
        self::assertSame([], $this->sent('POST'));
        self::assertFalse($this->api->changeListingType($this->provider, self::SELLER, self::ITEM, 'gold_special', true)['changed']);
        $r = $this->api->changeListingType($this->provider, self::SELLER, self::ITEM, 'gold_pro', true);
        self::assertTrue($r['changed']);
        self::assertSame('gold_special', $r['before']['listing_type_id']);
        self::assertSame('gold_pro', $r['after']['listing_type_id']);
    }

    public function testMercadoLivreErrorIsSanitizedAndLoggedWithoutToken(): void
    {
        $this->ok(['POST /items/' . self::ITEM . '/pictures' => [400, ['message' => 'bad Bearer APP_USR-123-abc', 'error' => 'validation_error', 'cause' => [['code' => 'item.pictures.invalid', 'message' => 'x']]]]]);
        $r = $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://cdn.example.com/a.jpg');
        self::assertFalse($r['changed']);
        self::assertSame(400, $r['http_status']);
        self::assertStringNotContainsString('APP_USR', json_encode($r));
        self::assertStringNotContainsString('APP_USR', json_encode($this->logs));
    }

    public function testNotAppliedIsReportedHonestly(): void
    {
        $this->ok(['POST /items/' . self::ITEM . '/pictures' => [201, ['id' => 'PIC04']]]);
        $r = $this->api->addPicture($this->provider, self::SELLER, self::ITEM, 'https://cdn.example.com/a.jpg');
        self::assertTrue($r['success']);
        self::assertFalse($r['changed']);
        self::assertArrayHasKey('warning', $r);
    }
}
