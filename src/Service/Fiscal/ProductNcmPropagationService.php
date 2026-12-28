<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\People;

/**
 * Sends the ERP NCM to every channel where the product is published (api-platform-integration#611).
 * Nothing is sent unless $apply. Products on the review list (NF-e and Mercado Livre disagree) are skipped.
 */
class ProductNcmPropagationService
{
    public function __construct(private readonly ProductNcmService $ncm)
    {
    }

    /**
     * @return array{dry_run: bool, channels: array<string, array<string, int>>, details: list<array<string, mixed>>}
     */
    public function propagate(People $company, ?string $onlyChannel, bool $apply): array
    {
        $companyId = (int) $company->getId();
        $erp = $this->ncm->storedNcms($companyId);
        $review = $this->ncm->reviewList($companyId);
        $titles = [];
        foreach ($this->ncm->products($companyId) as $product) {
            $titles[$product['id']] = $product;
        }
        $report = ['dry_run' => !$apply, 'channels' => [], 'details' => []];
        foreach ($this->ncm->channels() as $channel) {
            $key = $channel->channel();
            if ($onlyChannel !== null && $onlyChannel !== '' && $onlyChannel !== $key) {
                continue;
            }
            $counts = ['listings' => 0, 'no_erp_ncm' => 0, 'in_review' => 0, 'in_sync' => 0, 'would_send' => 0, 'sent' => 0, 'failed' => 0];
            $pushed = $this->ncm->pushedNcms($companyId, $key);
            foreach ($channel->listings($company) as $productId => $remoteId) {
                $counts['listings']++;
                $ncm = $erp[$productId] ?? null;
                if ($ncm === null) {
                    $counts['no_erp_ncm']++;
                    continue;
                }
                if (isset($review[$productId])) {
                    $counts['in_review']++;
                    continue;
                }
                $product = $titles[$productId] ?? ['sku' => '', 'product' => ''];
                $remote = $channel->remoteNcm($company, $productId, $remoteId, $product['sku']);
                if ($remote === $ncm) {
                    $counts['in_sync']++;
                    if (($pushed[$productId] ?? null) !== $ncm && $apply) {
                        $this->ncm->markPushed($productId, $key, $ncm);
                    }
                    continue;
                }
                $result = $channel->push($company, $productId, $remoteId, $product['sku'], $product['product'], $ncm, $apply);
                $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
                if ($result['status'] === 'sent') {
                    $this->ncm->markPushed($productId, $key, $ncm);
                }
                $report['details'][] = ['channel' => $key, 'product_id' => $productId, 'listing' => $remoteId, 'erp_ncm' => $ncm, 'remote_ncm' => $remote] + $result;
            }
            $report['channels'][$key] = $counts;
        }

        return $report;
    }
}
