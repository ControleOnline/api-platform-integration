<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreFeesService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Products a company already sells in the channels, for the per channel pricing (api-platform-integration#604).
 * Only reads: the Mercado Livre listings and their API fees come from the fee sync (config "mercado-livre-fees-items");
 * the cost is the product's current cost (Product::getCurrentCost, api-platform-products#27/#48): the preferred
 * supplier cost, fed by the purchase NF-e (integration#664 / accounting#68), else the product cost when it is real.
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
                'SELECT p.id, p.product, p.cost_price, p.cost_estimated, p.cost_source, (SELECT pp.cost_price FROM product_people pp WHERE pp.product_id = p.id AND pp.cost_price > 0 ORDER BY pp.priority, pp.cost_price LIMIT 1) AS supplier_cost'
                . ' FROM product p WHERE p.company_id = ? AND p.id IN (' . $in . ') ORDER BY p.id',
                [(int) $company->getId()]
            );
        } catch (\Throwable) {
            // Schema without the real cost columns (api-platform-products#48): no real cost known.
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT id, product, NULL AS cost_price, 1 AS cost_estimated, NULL AS cost_source, NULL AS supplier_cost FROM product WHERE company_id = ? AND id IN (' . $in . ') ORDER BY id',
                [(int) $company->getId()]
            );
        }
        $products = [];
        foreach ($rows as $row) {
            $supplier = (float) ($row['supplier_cost'] ?? 0);
            $own = (float) ($row['cost_price'] ?? 0) > 0 && (int) ($row['cost_estimated'] ?? 1) === 0 ? (float) $row['cost_price'] : null;
            $real = $supplier > 0 ? $supplier : $own;
            $products[] = [
                'ref' => self::REF_PREFIX . (int) $row['id'],
                'product_id' => (int) $row['id'],
                'name' => (string) $row['product'],
                // An estimated cost (e.g. half of the price) is not a purchase cost: no price is planned on it.
                'real_cost' => $real !== null ? round($real, 2) : null,
                'cost_source' => $supplier > 0 ? 'supplier' : ($row['cost_source'] ?? null),
                'mercadolivre' => array_values((array) ($listings[(string) $row['id']] ?? [])),
            ];
        }

        return $products;
    }
}
