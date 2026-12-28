<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mercado Livre as a stock channel. Sends the "own" warehouse quantity to the listing of each product, through the same
 * pushItemStock the ML routine uses: it only writes while "marketplace-stock-master" is "erp" and never touches Full.
 */
class MercadoLivreStockChannel implements MarketplaceStockChannelInterface
{
    public function __construct(
        private readonly MercadoLivreService $mercadoLivre,
        private readonly MercadoLivreStockService $stock,
        private readonly ExtraDataService $extraData,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function channelKey(): string
    {
        return 'mercadolivre';
    }

    public function isConnected(People $company): bool
    {
        foreach ($this->mercadoLivre->listConnectedProviders() as $provider) {
            if ((int) $provider->getId() === (int) $company->getId()) {
                return true;
            }
        }

        return false;
    }

    public function pushProducts(People $company, array $productIds): array
    {
        if (!$this->stock->canPushToMarketplace($company)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        $mapping = $this->stock->getMapping($company);
        if ($mapping === null) {
            return ['success' => true, 'skipped' => 'missing_mapping'];
        }
        $pushed = 0;
        $skipped = 0;
        $failures = [];
        foreach ($productIds as $productId) {
            $itemId = trim((string) ($this->extraData->getExtraDataValue('MercadoLivre', 'Product', (int) $productId, 'id') ?? ''));
            $available = $this->entityManager->getConnection()->fetchOne(
                'SELECT available FROM product_inventory WHERE inventory_id = ? AND product_id = ?',
                [$mapping['own'], (int) $productId]
            );
            if ($itemId === '' || $available === false || $available === null) {
                $skipped++;
                continue;
            }
            $result = $this->mercadoLivre->pushItemStock($company, $itemId, max(0, (int) floor((float) $available)));
            if (!empty($result['skipped']) || !empty($result['unchanged'])) {
                $skipped++;
            } elseif (!empty($result['success'])) {
                $pushed++;
            } else {
                $failures[] = ['product_id' => (int) $productId, 'item_id' => $itemId, 'error' => $result['error'] ?? 'request_failed'];
            }
        }

        return ['success' => $failures === [], 'pushed' => $pushed, 'skipped' => $skipped, 'failures' => $failures];
    }
}
