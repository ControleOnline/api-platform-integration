<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which ERP warehouse feeds the marketplaces (api-platform-integration#352). One source for every channel:
 * the sales warehouse ("Estoque loja"/galpão), never a fulfillment (Full) warehouse, whose stock lives at the
 * marketplace. Order: config "shopee-stock-inventories" ({"source": id} or id), then the "own" warehouse linked on the
 * Mercado Livre screen (so ML and Shopee share the same number), then the first sales warehouse of the company.
 */
class ShopeeStockPolicy
{
    public const CONFIG = 'shopee-stock-inventories';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly MercadoLivreStockService $mercadoLivreStock,
    ) {
    }

    public function sourceInventoryId(People $company): ?int
    {
        $configured = $this->configService->getConfig($company, self::CONFIG, true);
        $candidates = [
            is_array($configured) ? (int) ($configured['source'] ?? 0) : (int) $configured,
            (int) ($this->mercadoLivreStock->getMapping($company)['own'] ?? 0),
        ];
        foreach ($candidates as $id) {
            if ($id > 0 && $this->isSalesInventory($company, $id)) {
                return $id;
            }
        }
        $id = $this->entityManager->getConnection()->fetchOne(
            "SELECT id FROM inventory WHERE people_id = ? AND type = 'sales' ORDER BY id LIMIT 1",
            [(int) $company->getId()]
        );

        return $id !== false ? (int) $id : null;
    }

    /** Available quantity of the product in the source warehouse; null when it has no row there (never sent as zero). */
    public function available(People $company, int $productId): ?int
    {
        $inventory = $this->sourceInventoryId($company);
        if ($inventory === null) {
            return null;
        }
        $value = $this->entityManager->getConnection()->fetchOne(
            'SELECT available FROM product_inventory WHERE inventory_id = ? AND product_id = ?',
            [$inventory, $productId]
        );

        return $value === false || $value === null ? null : max(0, (int) floor((float) $value));
    }

    /** ERP -> channel pushes only run after the company switches "marketplace-stock-master" to "erp" (same switch as ML and Amazon). */
    public function isErpMaster(People $company): bool
    {
        return $this->mercadoLivreStock->canPushToMarketplace($company);
    }

    private function isSalesInventory(People $company, int $id): bool
    {
        $type = $this->entityManager->getConnection()->fetchOne(
            'SELECT type FROM inventory WHERE id = ? AND people_id = ?',
            [$id, (int) $company->getId()]
        );

        return $type === 'sales';
    }
}
