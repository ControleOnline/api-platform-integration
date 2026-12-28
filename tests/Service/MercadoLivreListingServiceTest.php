<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreListingService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/**
 * Listing writes used by the MCP tools (api-platform-mcp#230). The client is
 * mocked: Mercado Livre is never called.
 */
final class MercadoLivreListingServiceTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivreListingService $service;
    private People $provider;

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->service = new MercadoLivreListingService($this->client);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
    }

    public function testValidateOnlyNeverPublishes(): void
    {
        $this->client->expects(self::once())->method('validateItem')->willReturn(['status' => 204, 'body' => []]);
        $this->client->expects(self::never())->method('createItem');
        $this->client->expects(self::never())->method('findSellerItemIdsBySku');

        $result = $this->service->createItem($this->provider, '123', $this->item(), true, true);

        self::assertSame(['success' => true, 'validate_only' => true, 'valid' => true, 'published' => false], $result);
    }

    public function testValidateOnlyReportsSanitizedCauses(): void
    {
        $this->client->method('validateItem')->willReturn(['status' => 400, 'body' => [
            'message' => 'Validation error',
            'error' => 'validation_error',
            'status' => 400,
            'cause' => [[
                'code' => 'item.attributes.missing_required',
                'type' => 'error',
                'message' => 'The attributes [BRAND] are required',
                'department' => 'items',
                'cause_id' => 147,
            ]],
        ]]);

        $result = $this->service->createItem($this->provider, '123', $this->item(), true, true);

        self::assertFalse($result['valid']);
        self::assertFalse($result['success']);
        self::assertSame(400, $result['http_status']);
        self::assertSame('validation_error', $result['ml_error']);
        self::assertSame([['code' => 'item.attributes.missing_required', 'type' => 'error', 'message' => 'The attributes [BRAND] are required']], $result['causes']);
    }

    public function testCreateThenPauseReportsFinalStatus(): void
    {
        $this->client->method('findSellerItemIdsBySku')->with('123', 'IA-5255-PRETO')->willReturn([]);
        $this->client->expects(self::once())->method('createItem')->with($this->payload())
            ->willReturn(['status' => 201, 'body' => ['id' => 'MLB999', 'status' => 'active', 'permalink' => 'https://produto.mercadolivre.com.br/MLB-999']]);
        $this->client->expects(self::once())->method('updateItemStatus')->with('MLB999', 'paused')->willReturn(['id' => 'MLB999', 'status' => 'paused']);

        $result = $this->service->createItem($this->provider, '123', $this->item(), false, true);

        self::assertTrue($result['success']);
        self::assertSame('MLB999', $result['item_id']);
        self::assertSame('paused', $result['status']);
        self::assertTrue($result['paused_after_create']);
    }

    public function testCreateWithoutPauseKeepsRemoteStatus(): void
    {
        $this->client->method('findSellerItemIdsBySku')->willReturn([]);
        $this->client->method('createItem')->willReturn(['status' => 201, 'body' => ['id' => 'MLB1', 'status' => 'active']]);
        $this->client->expects(self::never())->method('updateItemStatus');

        $result = $this->service->createItem($this->provider, '123', $this->item(), false, false);

        self::assertSame('active', $result['status']);
        self::assertFalse($result['paused_after_create']);
    }

    public function testPauseFailureIsReportedNotHidden(): void
    {
        $this->client->method('findSellerItemIdsBySku')->willReturn([]);
        $this->client->method('createItem')->willReturn(['status' => 201, 'body' => ['id' => 'MLB1', 'status' => 'active']]);
        $this->client->method('updateItemStatus')->willReturn(null);
        $this->client->method('getLastError')->willReturn(['status' => 500, 'body' => ['message' => 'internal']]);

        $result = $this->service->createItem($this->provider, '123', $this->item(), false, true);

        self::assertTrue($result['published']);
        self::assertArrayHasKey('warning', $result);
        self::assertSame(500, $result['pause_error']['http_status']);
    }

    public function testDuplicateSkuIsRefusedAndExistingItemReturned(): void
    {
        $item = $this->item();
        $item['variations'] = [['attributes' => [['id' => 'SELLER_SKU', 'value_name' => 'IA-5255-AZUL']]]];
        $this->client->method('findSellerItemIdsBySku')->willReturnCallback(
            static fn (string $seller, string $sku): array => $sku === 'IA-5255-AZUL' ? ['MLB777'] : []
        );
        $this->client->expects(self::never())->method('createItem');

        $result = $this->service->createItem($this->provider, '123', $item, false, true);

        self::assertSame('duplicate_sku', $result['error']);
        self::assertFalse($result['published']);
        self::assertSame([['item_id' => 'MLB777', 'sku' => 'IA-5255-AZUL']], $result['existing_items']);
    }

    public function testCreateRequiresSkuAndFailsClosedWhenDuplicateCheckFails(): void
    {
        $this->client->expects(self::never())->method('createItem');
        $noSku = $this->item();
        unset($noSku['seller_custom_field']);
        self::assertSame('sku_required', $this->service->createItem($this->provider, '123', $noSku, false, true)['error']);

        $this->client->method('findSellerItemIdsBySku')->willReturn(null);
        $this->client->method('getLastError')->willReturn(['status' => 503, 'body' => []]);
        $result = $this->service->createItem($this->provider, '123', $this->item(), false, true);
        self::assertFalse($result['published']);
        self::assertSame('duplicate_check', $result['operation']);
    }

    public function testCreateErrorIsPropagatedSanitized(): void
    {
        $this->client->method('findSellerItemIdsBySku')->willReturn([]);
        $this->client->method('createItem')->willReturn(['status' => 403, 'body' => [
            'message' => 'invalid access token Bearer APP_USR-1234567890-abcdef',
            'error' => 'forbidden',
            'status' => 403,
            'cause' => [],
            'headers' => ['Authorization' => 'Bearer APP_USR-secret'],
        ]]);

        $result = $this->service->createItem($this->provider, '123', $this->item(), false, true);
        $json = json_encode($result, JSON_THROW_ON_ERROR);

        self::assertSame(403, $result['http_status']);
        self::assertSame('forbidden', $result['ml_error']);
        self::assertStringNotContainsString('APP_USR', $json);
        self::assertStringNotContainsString('headers', $json);
        self::assertFalse($result['published']);
    }

    public function testUpdateFieldsAndError(): void
    {
        $this->client->expects(self::exactly(2))->method('updateItem')
            ->with('MLB1', ['price' => 280, 'available_quantity' => 3])
            ->willReturnOnConsecutiveCalls(
                ['status' => 200, 'body' => ['id' => 'MLB1', 'price' => 280, 'available_quantity' => 3, 'status' => 'paused', 'seller_id' => 1]],
                ['status' => 400, 'body' => ['message' => 'Price below minimum', 'error' => 'item.price.invalid', 'cause' => [['code' => 'item.price.invalid', 'message' => 'min 8']]]],
            );

        $ok = $this->service->updateItem($this->provider, 'MLB1', ['price' => 280, 'available_quantity' => 3]);
        self::assertTrue($ok['success']);
        self::assertSame(['price', 'available_quantity'], $ok['updated_fields']);
        self::assertSame(['id' => 'MLB1', 'price' => 280, 'available_quantity' => 3, 'status' => 'paused'], $ok['item']);

        $error = $this->service->updateItem($this->provider, 'MLB1', ['price' => 280, 'available_quantity' => 3]);
        self::assertFalse($error['success']);
        self::assertSame('item.price.invalid', $error['causes'][0]['code']);
        self::assertSame('MLB1', $error['item_id']);
    }

    public function testStatusUsesExistingClientMethod(): void
    {
        $this->client->expects(self::once())->method('updateItemStatus')->with('MLB1', 'closed')->willReturn(['status' => 'closed']);

        self::assertSame(
            ['success' => true, 'item_id' => 'MLB1', 'requested_status' => 'closed', 'status' => 'closed'],
            $this->service->updateItemStatus($this->provider, 'MLB1', 'closed')
        );
        self::assertSame('invalid_status', $this->service->updateItemStatus($this->provider, 'MLB1', 'deleted')['error']);
    }

    public function testStatusErrorComesFromLastError(): void
    {
        $this->client->method('updateItemStatus')->willReturn(null);
        $this->client->method('getLastError')->willReturn(['status' => 400, 'body' => ['message' => 'Item under review', 'error' => 'item.status.invalid']]);

        $result = $this->service->updateItemStatus($this->provider, 'MLB1', 'active');

        self::assertFalse($result['success']);
        self::assertSame('Item under review', $result['message']);
    }

    public function testDescriptionAndCategoryAttributes(): void
    {
        $this->client->method('updateItemDescription')->with('MLB1', "Linha 1\nLinha 2")->willReturn(['status' => 200, 'body' => ['plain_text' => "Linha 1\nLinha 2"]]);
        self::assertSame(['success' => true, 'item_id' => 'MLB1', 'description_length' => 15], $this->service->updateItemDescription($this->provider, 'MLB1', "Linha 1\nLinha 2"));

        $this->client->method('getCategoryAttributes')->with('MLB1234')->willReturn([['id' => 'BRAND', 'tags' => ['required' => true]]]);
        $attributes = $this->service->getCategoryAttributes($this->provider, 'MLB1234');
        self::assertTrue($attributes['success']);
        self::assertSame('BRAND', $attributes['attributes'][0]['id']);
    }

    public function testExtractSkusCoversItemAndVariations(): void
    {
        self::assertSame(['A', 'B', 'C'], MercadoLivreListingService::extractSkus([
            'seller_custom_field' => 'A',
            'attributes' => [['id' => 'SELLER_SKU', 'value_name' => 'B'], ['id' => 'BRAND', 'value_name' => 'X']],
            'variations' => [['seller_custom_field' => 'C'], ['attributes' => [['id' => 'seller_sku', 'value_name' => 'A']]]],
        ]));
    }

    public function testUploadClipToActiveItemEntersModeration(): void
    {
        $video = "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 64);
        $this->client->method('getItem')->with('MLB8197502708')->willReturn(['id' => 'MLB8197502708', 'status' => 'active']);
        $this->client->expects(self::once())->method('uploadItemClip')
            ->with('MLB8197502708', 'cayatek-ia5255.mp4', $video, 'video/mp4', 'MLB')
            ->willReturn(['status' => 201, 'body' => ['status' => 'accepted', 'clip_uuid' => 'clip-123', 'site_ids' => ['MLB']]]);

        $result = $this->service->uploadItemClip($this->provider, 'MLB8197502708', 'cayatek-ia5255.mp4', $video);

        self::assertTrue($result['success']);
        self::assertSame('clip-123', $result['clip_uuid']);
        self::assertSame('accepted', $result['status']);
        self::assertSame(['MLB'], $result['site_ids']);
    }

    public function testUploadClipRejectsInvalidVideoAndInactiveItemWithoutUploading(): void
    {
        $this->client->expects(self::never())->method('uploadItemClip');
        $this->client->method('getItem')->willReturn(['id' => 'MLB1', 'status' => 'paused']);

        $invalid = $this->service->uploadItemClip($this->provider, 'MLB1', 'foto.jpg', 'not-a-video');
        self::assertSame('invalid_video', $invalid['error']);

        $fakeMp4 = $this->service->uploadItemClip($this->provider, 'MLB1', 'clip.mp4', 'plain text, not iso-bmff');
        self::assertSame('invalid_video', $fakeMp4['error']);

        $paused = $this->service->uploadItemClip($this->provider, 'MLB1', 'clip.mp4', "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 16));
        self::assertSame('item_not_active', $paused['error']);
    }

    public function testUploadClipPolicyAgent403IsSanitizedWithSellerPanelHint(): void
    {
        $this->client->method('getItem')->willReturn(['id' => 'MLB1', 'status' => 'active']);
        $this->client->method('uploadItemClip')->willReturn(['status' => 403, 'body' => [
            'message' => 'Forbidden by PolicyAgent APP_USR-123456789-secret',
            'error' => 'PA_UNAUTHORIZED_RESULT_FROM_POLICIES',
            'status' => 403,
        ]]);

        $result = $this->service->uploadItemClip($this->provider, 'MLB1', 'clip.mp4', "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 16));

        self::assertFalse($result['success']);
        self::assertSame(403, $result['http_status']);
        self::assertSame('PA_UNAUTHORIZED_RESULT_FROM_POLICIES', $result['ml_error']);
        self::assertStringNotContainsString('APP_USR', $result['message']);
        self::assertStringContainsString('tela do vendedor', $result['hint']);
    }

    public function testGetItemClipsMapsModerationAndEmptyList(): void
    {
        $this->client->method('getItemClips')->willReturnOnConsecutiveCalls(
            ['status' => 200, 'body' => ['parent_item_id' => 'MLB1', 'clips' => [
                ['clip_uuid' => 'clip-1', 'metadata' => [['site_id' => 'MLB', 'status' => 'UNDER_REVIEW']]],
            ]]],
            ['status' => 404, 'body' => ['message' => 'No clips found for itemId: MLB2']],
        );

        $result = $this->service->getItemClips($this->provider, 'MLB1');
        self::assertTrue($result['success']);
        self::assertSame([['clip_uuid' => 'clip-1', 'metadata' => [['site_id' => 'MLB', 'status' => 'UNDER_REVIEW']]]], $result['clips']);

        self::assertSame(['success' => true, 'item_id' => 'MLB2', 'clips' => []], $this->service->getItemClips($this->provider, 'MLB2'));
    }

    /** @return array<string, mixed> */
    private function item(): array
    {
        return [
            'title' => 'Produto de teste',
            'category_id' => 'MLB1234',
            'price' => 280,
            'currency_id' => 'BRL',
            'available_quantity' => 1,
            'buying_mode' => 'buy_it_now',
            'listing_type_id' => 'gold_special',
            'condition' => 'new',
            'seller_custom_field' => 'IA-5255-PRETO',
            'ncm' => '8517.62.77',
        ];
    }

    /** What reaches Mercado Livre: the same item without the ERP-only NCM key. */
    private function payload(): array
    {
        $item = $this->item();
        unset($item['ncm']);

        return $item;
    }

    public function testPublishingWithoutNcmIsRefusedBeforeAnyRequest(): void
    {
        $this->client->expects(self::never())->method('validateItem');
        $this->client->expects(self::never())->method('createItem');
        $this->client->expects(self::never())->method('findSellerItemIdsBySku');
        $item = $this->payload();

        self::assertSame('ncm_required', $this->service->createItem($this->provider, '123', $item, false, true)['error']);
        self::assertSame('ncm_required', $this->service->createItem($this->provider, '123', $item, true, true)['error']);
        $item['ncm'] = '1234';
        self::assertSame('ncm_required', $this->service->createItem($this->provider, '123', $item, false, true)['error']);
    }

    public function testNcmIsRegisteredAsFiscalDataAndNeverSentInTheItemBody(): void
    {
        $this->client->method('findSellerItemIdsBySku')->willReturn([]);
        $this->client->expects(self::once())->method('createItem')->with($this->payload())
            ->willReturn(['status' => 201, 'body' => ['id' => 'MLB9', 'status' => 'active']]);
        $this->client->expects(self::once())->method('requestRaw')
            ->with('POST', '/items/fiscal_information', self::stringContains('"ncm":"85176277"'), 'application/json', $this->provider)
            ->willReturn(['status' => 201, 'body' => []]);

        $result = $this->service->createItem($this->provider, '123', $this->item(), false, false);

        self::assertTrue($result['ncm_registered']);
        self::assertSame('85176277', $result['ncm']);
    }
}
