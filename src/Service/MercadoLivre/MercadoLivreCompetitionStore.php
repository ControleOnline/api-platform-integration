<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\ExtraDataService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Last competition reading of each listing linked to a product (api-platform-integration#413), kept as JSON in the
 * product extra data (context MercadoLivre, field price_to_win) like the other per-listing marketplace data. Only
 * listings linked to a product of the company are stored; the reading date travels inside the snapshot.
 */
class MercadoLivreCompetitionStore
{
    public const CONTEXT = 'MercadoLivre';
    public const FIELD = 'price_to_win';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ExtraDataService $extraDataService,
    ) {
    }

    /** @return list<array{product_id: int, item_id: string, product: ?string, sku: ?string}> listings linked to products of the company */
    public function linkedListings(People $company): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT p.id AS product_id, de.data_value AS item_id, p.product AS product, p.sku AS sku
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product'
                AND p.company_id = :company AND p.active = 1 AND de.data_value <> ''
              ORDER BY p.id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId()]
        );

        $listings = [];
        foreach ($rows as $row) {
            $itemId = strtoupper(trim((string) $row['item_id']));
            if (MercadoLivrePricingAutomationApi::validItemId($itemId) && !isset($listings[$itemId])) {
                $listings[$itemId] = [
                    'product_id' => (int) $row['product_id'],
                    'item_id' => $itemId,
                    'product' => $row['product'] !== null ? (string) $row['product'] : null,
                    'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
                ];
            }
        }

        return array_values($listings);
    }

    /** @return array<string, mixed>|null */
    public function find(int $productId): ?array
    {
        $raw = $this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, self::FIELD);
        $value = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($value) ? $value : null;
    }

    /** @param array<string, mixed> $snapshot */
    public function save(int $productId, array $snapshot): void
    {
        $this->extraDataService->upsertExtraDataValue(
            self::CONTEXT,
            'Product',
            $productId,
            self::FIELD,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'text',
            'mercadolivre'
        );
    }

    /**
     * Stored snapshots of the company's linked listings plus the minimum price last sent to the automation.
     *
     * @return list<array<string, mixed>> one row per linked listing: listing data + snapshot (null = never read)
     */
    public function rows(People $company): array
    {
        $rows = [];
        foreach ($this->linkedListings($company) as $listing) {
            $rows[] = $listing + [
                'snapshot' => $this->find($listing['product_id']),
                'minimum_price' => $this->minimumPrice($listing['product_id']),
            ];
        }

        return $rows;
    }

    private function minimumPrice(int $productId): ?float
    {
        $value = $this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, 'pricing_automation_min');

        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }
}
