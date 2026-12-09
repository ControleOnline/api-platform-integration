<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpFeedOperations;
use ControleOnline\Service\Amazon\AmazonSpListingOperations;
use ControleOnline\Service\Amazon\AmazonSpOrderImporter;
use ControleOnline\Service\Amazon\AmazonSpOrderOperations;
use ControleOnline\Service\Amazon\AmazonSpWriteAudit;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\Client\AmazonSpClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class AmazonSpFeedAndOrderOperationsTest extends TestCase
{
    public function testListingsFeedCreatesDocumentUploadsAndCreatesFeed(): void
    {
        $company = $this->createStub(People::class);
        $client = $this->createMock(AmazonSpClient::class);
        $client->expects(self::once())->method('uploadDocument')
            ->with('https://s3/upload', self::callback(static function (string $body): bool {
                $feed = json_decode($body, true);

                return $feed['header']['sellerId'] === 'A1SELLER' && $feed['messages'][0]['sku'] === 'SKU-1';
            }), 'application/json; charset=UTF-8')
            ->willReturn(true);
        $service = $this->service($client, [
            ['POST', '/feeds/2021-06-30/documents', ['success' => true, 'status' => 201, 'data' => ['feedDocumentId' => 'doc-1', 'url' => 'https://s3/upload']]],
            ['POST', '/feeds/2021-06-30/feeds', ['success' => true, 'status' => 202, 'data' => ['feedId' => '5001']]],
        ]);

        $result = (new AmazonSpFeedOperations($this->createStub(EntityManagerInterface::class), $service, new AmazonSpWriteAudit()))
            ->submitListingsFeed($company, [['messageId' => 1, 'sku' => 'SKU-1', 'operationType' => 'PATCH']]);

        self::assertSame(['success' => true, 'feed_id' => '5001', 'messages' => 1], $result);
    }

    public function testFeedFailureStopsBeforeUpload(): void
    {
        $client = $this->createMock(AmazonSpClient::class);
        $client->expects(self::never())->method('uploadDocument');
        $service = $this->service($client, [
            ['POST', '/feeds/2021-06-30/documents', ['success' => false, 'status' => 429, 'data' => [], 'error' => 'QuotaExceeded']],
        ]);

        $result = (new AmazonSpFeedOperations($this->createStub(EntityManagerInterface::class), $service, new AmazonSpWriteAudit()))
            ->submitListingsFeed($this->createStub(People::class), []);

        self::assertSame(['success' => false, 'error' => 'QuotaExceeded'], $result);
    }

    public function testDoneFeedReturnsProcessingReport(): void
    {
        $client = $this->createStub(AmazonSpClient::class);
        $client->method('downloadDocument')->willReturn((string) json_encode([
            'summary' => ['messagesProcessed' => 2, 'messagesAccepted' => 1, 'messagesInvalid' => 1],
            'issues' => [['messageId' => 2, 'code' => '90220', 'severity' => 'ERROR']],
        ]));
        $service = $this->service($client, [
            ['GET', '/feeds/2021-06-30/feeds/5001', ['success' => true, 'status' => 200, 'data' => ['feedId' => '5001', 'processingStatus' => 'DONE', 'resultFeedDocumentId' => 'res-1']]],
            ['GET', '/feeds/2021-06-30/documents/res-1', ['success' => true, 'status' => 200, 'data' => ['url' => 'https://s3/result', 'compressionAlgorithm' => 'GZIP']]],
        ]);

        $feed = (new AmazonSpFeedOperations($this->createStub(EntityManagerInterface::class), $service, new AmazonSpWriteAudit()))
            ->getFeed($this->createStub(People::class), '5001');

        self::assertSame('DONE', $feed['processing_status']);
        self::assertSame(1, $feed['result']['summary']['messagesInvalid']);
        self::assertSame('90220', $feed['result']['issues'][0]['code']);
    }

    public function testGetOrderFollowsItemPagination(): void
    {
        $service = $this->service($this->createStub(AmazonSpClient::class), [
            ['GET', '/orders/v0/orders/111-1', ['success' => true, 'status' => 200, 'data' => ['payload' => ['AmazonOrderId' => '111-1', 'OrderStatus' => 'Unshipped', 'BuyerInfo' => ['BuyerEmail' => 'x@y']]]]],
            ['GET', '/orders/v0/orders/111-1/orderItems', ['success' => true, 'status' => 200, 'data' => ['payload' => ['OrderItems' => [['SellerSKU' => 'A', 'QuantityOrdered' => 1]], 'NextToken' => 'n2']]]],
            ['GET', '/orders/v0/orders/111-1/orderItems', ['success' => true, 'status' => 200, 'data' => ['payload' => ['OrderItems' => [['SellerSKU' => 'B', 'QuantityOrdered' => 2]]]]]],
        ]);

        $order = (new AmazonSpOrderOperations($service, $this->createStub(AmazonSpOrderImporter::class)))
            ->getOrder($this->createStub(People::class), '111-1');

        self::assertSame(['A', 'B'], array_column($order['items'], 'sku'));
        self::assertSame('Unshipped', $order['order']['status']);
        self::assertStringNotContainsString('x@y', (string) json_encode($order), 'buyer PII must not be returned');
    }

    public function testQuantityPatchUsesListingProductTypeAndIsAudited(): void
    {
        $service = $this->service($this->createStub(AmazonSpClient::class), [
            ['GET', '/listings/2021-08-01/items/A1SELLER/SKU%201', ['success' => true, 'status' => 200, 'data' => ['summaries' => [['productType' => 'SHOES']]]]],
            ['PATCH', '/listings/2021-08-01/items/A1SELLER/SKU%201', ['success' => true, 'status' => 200, 'data' => ['status' => 'ACCEPTED', 'submissionId' => 'sub-1']]],
        ], function (array $options): void {
            if (isset($options['json'])) {
                self::assertSame('SHOES', $options['json']['productType']);
                self::assertSame(4, $options['json']['patches'][0]['value'][0]['quantity']);
            }
        });
        $audit = $this->createMock(AmazonSpWriteAudit::class);
        $audit->expects(self::once())->method('record')->with(self::anything(), 'update_quantity', ['sku' => 'SKU 1', 'quantity' => 4]);

        $result = (new AmazonSpListingOperations($service, $audit))->updateQuantity($this->createStub(People::class), 'SKU 1', 4);

        self::assertSame('ACCEPTED', $result['status']);
    }

    /** @param list<array{0:string,1:string,2:array}> $calls expected SP-API calls in order */
    private function service(AmazonSpClient $client, array $calls, ?\Closure $inspect = null): AmazonSpService
    {
        $service = $this->createStub(AmazonSpService::class);
        $service->method('client')->willReturn($client);
        $service->method('sellerId')->willReturn('A1SELLER');
        $service->method('marketplaceIds')->willReturn(['A2Q3Y263D00KWC']);
        $service->method('call')->willReturnCallback(function (People $company, string $method, string $path, array $options = []) use (&$calls, $inspect): array {
            $expected = array_shift($calls);
            self::assertNotNull($expected, 'unexpected call ' . $method . ' ' . $path);
            self::assertSame([$expected[0], $expected[1]], [$method, $path]);
            $inspect?->__invoke($options);

            return $expected[2];
        });

        return $service;
    }
}
