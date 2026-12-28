<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\AmazonSpService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Asynchronous bulk writes through JSON_LISTINGS_FEED (Feeds API 2021-06-30):
 * create document -> upload -> create feed -> poll status -> read result report.
 *
 * @see https://developer-docs.amazon.com/sp-api/docs/feeds-api-v2021-06-30-reference
 */
class AmazonSpFeedOperations
{
    private const FEEDS = '/feeds/2021-06-30';
    private const FEED_TYPE = 'JSON_LISTINGS_FEED';
    private const CONTENT_TYPE = 'application/json; charset=UTF-8';
    private const MAX_MESSAGES = 10000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmazonSpService $amazonSpService,
        private readonly AmazonSpWriteAudit $audit,
        private readonly ?AmazonSpStockSource $stockSource = null,
    ) {
    }

    /**
     * Pushes the ERP stock of the own warehouse (never Full, see AmazonSpStockSource) of the company's products,
     * matched by SKU, to Amazon.
     * @param list<string> $skus optional subset; empty = every active product with SKU
     * @param list<int> $productIds optional subset by product
     */
    public function syncStock(People $company, array $skus = [], int $limit = 500, bool $dryRun = false, array $productIds = []): array
    {
        $source = $this->stockSource;
        if ($source === null || $source->ownInventoryId($company) === null) {
            return ['success' => false, 'error' => 'missing_stock_inventory'];
        }
        $quantities = $source->quantities($company, $skus, max(1, min(self::MAX_MESSAGES, $limit)), $productIds);
        if ($quantities === []) {
            return ['success' => false, 'error' => 'no_products_with_sku'];
        }
        if ($dryRun) {
            return ['success' => true, 'dry_run' => true, 'skus' => array_map('strval', array_keys($quantities)), 'quantities' => $quantities];
        }
        $messages = [];
        foreach ($quantities as $sku => $quantity) {
            $messages[] = [
                'messageId' => count($messages) + 1,
                'sku' => (string) $sku,
                'operationType' => 'PATCH',
                'productType' => 'PRODUCT',
                'patches' => [[
                    'op' => 'replace',
                    'path' => '/attributes/fulfillment_availability',
                    'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $quantity]],
                ]],
            ];
        }
        $result = $this->submitListingsFeed($company, $messages);
        if (!empty($result['success'])) {
            $this->amazonSpService->store()->storeState($company, [
                'last_stock_feed_id' => $result['feed_id'],
                'last_stock_sync_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $this->audit->record($company, 'sync_stock_feed', ['skus' => count($messages)], $result);

        return $result + ['skus' => array_map('strval', array_keys($quantities)), 'quantities' => $quantities];
    }

    /** Channel hook: re-sends the ERP quantity of these products. Only while the ERP is the stock master. */
    public function pushProducts(People $company, array $productIds): array
    {
        if ($this->stockSource === null || !$this->stockSource->isErpMaster($company)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        if (!$this->amazonSpService->store()->isConnected($company)) {
            return ['success' => true, 'skipped' => 'not_connected'];
        }

        return $this->syncStock($company, [], self::MAX_MESSAGES, false, $productIds);
    }

    public function submitListingsFeed(People $company, array $messages): array
    {
        $created = $this->amazonSpService->call($company, 'POST', self::FEEDS . '/documents', ['json' => ['contentType' => self::CONTENT_TYPE]]);
        $url = (string) ($created['data']['url'] ?? '');
        $documentId = (string) ($created['data']['feedDocumentId'] ?? '');
        if (empty($created['success']) || $url === '' || $documentId === '') {
            return ['success' => false, 'error' => $created['error'] ?? 'feed_document_failed'];
        }
        $content = (string) json_encode([
            'header' => ['sellerId' => $this->amazonSpService->sellerId($company), 'version' => '2.0', 'issueLocale' => 'pt_BR'],
            'messages' => $messages,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!$this->amazonSpService->client()->uploadDocument($url, $content, self::CONTENT_TYPE)) {
            return ['success' => false, 'error' => 'feed_upload_failed'];
        }
        $feed = $this->amazonSpService->call($company, 'POST', self::FEEDS . '/feeds', ['json' => [
            'feedType' => self::FEED_TYPE,
            'marketplaceIds' => $this->amazonSpService->marketplaceIds($company),
            'inputFeedDocumentId' => $documentId,
        ]]);
        if (empty($feed['success'])) {
            return ['success' => false, 'error' => $feed['error'] ?? 'create_feed_failed'];
        }

        return ['success' => true, 'feed_id' => (string) ($feed['data']['feedId'] ?? ''), 'messages' => count($messages)];
    }

    /** Feed status; once DONE, also returns the processing summary and issues. */
    public function getFeed(People $company, string $feedId): array
    {
        $feed = $this->amazonSpService->call($company, 'GET', self::FEEDS . '/feeds/' . rawurlencode(trim($feedId)));
        if (empty($feed['success'])) {
            return ['success' => false, 'error' => $feed['error'] ?? 'request_failed'];
        }
        $data = $feed['data'];
        $response = [
            'success' => true,
            'feed_id' => $data['feedId'] ?? $feedId,
            'feed_type' => $data['feedType'] ?? null,
            'processing_status' => $data['processingStatus'] ?? null,
            'created_time' => $data['createdTime'] ?? null,
            'processing_end_time' => $data['processingEndTime'] ?? null,
        ];
        $resultDocumentId = (string) ($data['resultFeedDocumentId'] ?? '');
        if ($resultDocumentId !== '') {
            $response['result'] = $this->readResultDocument($company, $resultDocumentId);
        }

        return $response;
    }

    private function readResultDocument(People $company, string $documentId): ?array
    {
        $document = $this->amazonSpService->call($company, 'GET', self::FEEDS . '/documents/' . rawurlencode($documentId));
        $url = (string) ($document['data']['url'] ?? '');
        if (empty($document['success']) || $url === '') {
            return null;
        }
        $content = $this->amazonSpService->client()->downloadDocument($url, $document['data']['compressionAlgorithm'] ?? null);
        $report = json_decode((string) $content, true);
        if (!is_array($report)) {
            return null;
        }

        return [
            'summary' => $report['summary'] ?? null,
            'issues' => array_slice(is_array($report['issues'] ?? null) ? $report['issues'] : [], 0, 100),
        ];
    }
}
