<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreFeesService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Products a company already sells in the channels, for the per channel pricing (api-platform-integration#604).
 * Only reads: the Mercado Livre listings and their API fees come from the fee sync (config "mercado-livre-fees-items");
 * the cost is the real purchase cost kept in product.cost_price (NF-e, integration#664 / accounting#68).
 */
class ChannelProducts
{
    public const REF_PREFIX = 'product:';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreFeesService $fees,
    ) {
    }

    /**
     * @return list<array{ref: string, product_id: int, name: string, real_cost: ?float, cost_source: ?string, mercadolivre: list<array<string, mixed>>}>
     */
    public function of(People $company, ?int $onlyProduct = null): array
    {
        $listings = $this->fees->getItems($company);
        $ids = array_values(array_filter(array_map('intval', array_keys($listings)), static fn (int $id): bool => $id > 0 && ($onlyProduct === null || $id === $onlyProduct)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids); // integers only, filtered above
        try {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, product, cost_price, cost_estimated, cost_source FROM product WHERE company_id = ? AND id IN (' . $in . ') ORDER BY id',
                [(int) $company->getId()]
            );
        } catch (\Throwable) {
            // Schema without the real cost columns (api-platform-products#48): no real cost known.
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, product, NULL AS cost_price, 1 AS cost_estimated, NULL AS cost_source FROM product WHERE company_id = ? AND id IN (' . $in . ') ORDER BY id',
                [(int) $company->getId()]
            );
        }
        $products = [];
        foreach ($rows as $row) {
            $real = (float) ($row['cost_price'] ?? 0) > 0 && (int) ($row['cost_estimated'] ?? 1) === 0;
            $products[] = [
                'ref' => self::REF_PREFIX . (int) $row['id'],
                'product_id' => (int) $row['id'],
                'name' => (string) $row['product'],
                // An estimated cost (e.g. half of the price) is not a purchase cost: no price is planned on it.
                'real_cost' => $real ? round((float) $row['cost_price'], 2) : null,
                'cost_source' => $row['cost_source'] ?? null,
                'mercadolivre' => array_values((array) ($listings[(string) $row['id']] ?? [])),
            ];
        }

        return $products;
    }
}
