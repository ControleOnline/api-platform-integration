<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreCatalogEligibility;
use ControleOnline\Service\MercadoLivre\MercadoLivreCatalogEligibilityApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Catalog eligibility read and opt-in (api-platform-integration#428). Mercado Livre is mocked. */
final class MercadoLivreCatalogEligibilityApiTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivreCatalogEligibilityApi $api;
    private People $provider;
    /** @var list<array{string, string, array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->api = new MercadoLivreCatalogEligibilityApi($this->client);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
    }

    /** @param list<?array> $responses in call order; null = failed request with $error */
    private function script(array $responses, ?array $error = null): void
    {
        $this->client->method('requestApi')->willReturnCallback(function (string $method, string $path, array $options = []) use (&$responses): ?array {
            $this->calls[] = [$method, $path, $options];

            return array_shift($responses);
        });
        $this->client->method('getLastError')->willReturn($error);
    }

    private static function plain(string $status): array
    {
        return ['id' => 'MLB1', 'site_id' => 'MLB', 'domain_id' => 'MLB-MICROWAVES', 'buy_box_eligible' => true, 'reason' => null, 'status' => $status, 'variations' => [], 'site_items' => []];
    }

    private static function withVariations(): array
    {
        return ['id' => 'MLB2', 'site_id' => 'MLB', 'domain_id' => 'MLB-CELLPHONES', 'status' => null, 'variations' => [
            ['id' => 11, 'status' => 'READY_FOR_OPTIN', 'buy_box_eligible' => true],
            ['id' => 22, 'status' => 'ALREADY_OPTED_IN', 'buy_box_eligible' => true],
        ]];
    }

    public function testNormalizeNeverCallsUnknownEligible(): void
    {
        $result = MercadoLivreCatalogEligibility::normalize(['id' => 'MLB9', 'status' => null, 'variations' => []], 'MLB9');
        self::assertSame('unknown', $result['status']);
        self::assertFalse($result['eligible_for_optin']);
        self::assertSame('unknown', MercadoLivreCatalogEligibility::normalize(['status' => 'SOMETHING_NEW'], 'MLB9')['status']);
    }

    public function testNormalizeVariationsPicksReadyAndListsThem(): void
    {
        $result = MercadoLivreCatalogEligibility::normalize(self::withVariations(), 'MLB2');
        self::assertSame('READY_FOR_OPTIN', $result['status']);
        self::assertTrue($result['eligible_for_optin']);
        self::assertSame([11], $result['ready_variation_ids']);
        self::assertTrue($result['has_variations']);
    }

    public function testReadSingleUsesTheItemEndpoint(): void
    {
        $this->script([self::plain('NOT_ELIGIBLE')]);
        $result = $this->api->read($this->provider, ['mlb1']);

        self::assertTrue($result['success']);
        self::assertSame('/items/MLB1/catalog_listing_eligibility', $this->calls[0][1]);
        self::assertSame('NOT_ELIGIBLE', $result['items'][0]['status']);
        self::assertSame(1, $result['summary']['NOT_ELIGIBLE']);
        self::assertSame(0, $result['summary']['eligible_for_optin']);
    }

    public function testReadSeveralUsesMultigetAndReportsMissingAnswers(): void
    {
        $this->script([[self::plain('READY_FOR_OPTIN'), self::withVariations()]]);
        $result = $this->api->read($this->provider, ['MLB1', 'MLB2', 'MLB3']);

        self::assertSame('/multiget/catalog_listing_eligibility', $this->calls[0][1]);
        self::assertSame(['ids' => 'MLB1,MLB2,MLB3'], $this->calls[0][2]['query']);
        self::assertCount(2, $result['items']);
        self::assertSame([['item_id' => 'MLB3', 'error' => 'no_answer']], $result['errors']);
        self::assertSame(2, $result['summary']['eligible_for_optin']);
    }

    public function testReadValidatesIds(): void
    {
        $this->client->expects(self::never())->method('requestApi');
        self::assertSame('invalid_item_id', $this->api->read($this->provider, ['bad'])['error']);
        self::assertSame('invalid_item_id', $this->api->read($this->provider, [])['error']);
        $many = array_map(static fn (int $i): string => 'MLB' . $i, range(1, 21));
        self::assertSame('too_many_items', $this->api->read($this->provider, $many)['error']);
    }

    public function testReadErrorIsSanitized(): void
    {
        $this->script([null], ['status' => 403, 'body' => ['message' => 'forbidden', 'access_token' => 'SECRET']]);
        $result = $this->api->read($this->provider, ['MLB1']);

        self::assertFalse($result['success']);
        self::assertSame(403, $result['http_status']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testOptInPostsOnlyWhenReadyAndReturnsBeforeAfter(): void
    {
        $this->script([
            self::plain('READY_FOR_OPTIN'),
            ['id' => 'MLB77', 'catalog_listing' => true],
            self::plain('ALREADY_OPTED_IN'),
        ]);
        $result = $this->api->optIn($this->provider, 'mlb1', 'mlb555');

        self::assertTrue($result['success']);
        self::assertTrue($result['changed']);
        self::assertSame('MLB77', $result['catalog_item_id']);
        self::assertSame('READY_FOR_OPTIN', $result['before']['status']);
        self::assertSame('ALREADY_OPTED_IN', $result['after']['status']);
        self::assertSame(['POST', '/items/catalog_listings', ['json' => ['item_id' => 'MLB1', 'catalog_product_id' => 'MLB555']]], $this->calls[1]);
    }

    public function testOptInWithVariationSendsVariationId(): void
    {
        $this->script([self::withVariations(), ['id' => 'MLB78'], self::withVariations()]);
        $result = $this->api->optIn($this->provider, 'MLB2', 'MLB555', 11);

        self::assertTrue($result['success']);
        self::assertSame(11, $this->calls[1][2]['json']['variation_id']);
    }

    public function testOptInRefusedWithoutCallingPostWhenNotReady(): void
    {
        $this->script([self::plain('NOT_ELIGIBLE')]);
        $result = $this->api->optIn($this->provider, 'MLB1', 'MLB555');

        self::assertFalse($result['success']);
        self::assertFalse($result['changed']);
        self::assertSame('not_ready_for_optin', $result['error']);
        self::assertCount(1, $this->calls, 'only the eligibility read; no POST');
    }

    public function testOptInVariationRules(): void
    {
        $this->script([self::withVariations(), self::withVariations(), self::withVariations(), self::plain('READY_FOR_OPTIN')]);
        self::assertSame('variation_required', $this->api->optIn($this->provider, 'MLB2', 'MLB555')['error']);
        self::assertSame('not_ready_for_optin', $this->api->optIn($this->provider, 'MLB2', 'MLB555', 22)['error']);
        self::assertSame('unknown_variation', $this->api->optIn($this->provider, 'MLB2', 'MLB555', 99)['error']);
        self::assertSame('unknown_variation', $this->api->optIn($this->provider, 'MLB1', 'MLB555', 5)['error']);
        foreach ($this->calls as $call) {
            self::assertSame('GET', $call[0]);
        }
    }

    public function testOptInPostFailureKeepsBeforeAndSanitizesError(): void
    {
        $this->script([self::plain('READY_FOR_OPTIN'), null], ['status' => 400, 'body' => ['message' => 'Item cannot be catalog listing', 'error' => 'item.catalog_listing.not_eligible', 'authorization' => 'Bearer SECRET']]);
        $result = $this->api->optIn($this->provider, 'MLB1', 'MLB555');

        self::assertFalse($result['success']);
        self::assertFalse($result['changed']);
        self::assertSame(400, $result['http_status']);
        self::assertSame('READY_FOR_OPTIN', $result['before']['status']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testOptInValidatesArgumentsBeforeAnyRequest(): void
    {
        $this->client->expects(self::never())->method('requestApi');
        self::assertSame('invalid_item_id', $this->api->optIn($this->provider, 'x', 'MLB555')['error']);
        self::assertSame('invalid_catalog_product_id', $this->api->optIn($this->provider, 'MLB1', '')['error']);
        self::assertSame('invalid_variation_id', $this->api->optIn($this->provider, 'MLB1', 'MLB555', 0)['error']);
    }
}
