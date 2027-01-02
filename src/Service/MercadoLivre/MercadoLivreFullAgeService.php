<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivreService;

/**
 * Age of the stock of a product in Mercado Livre Full (api-platform-integration#767), read from the real Full stock
 * operations of each inventory_id of its listing (MercadoLivreFullApi::stockAge) and kept in the product extra data
 * (context MercadoLivre, field full_age) as a proven record (MercadoLivreFullBurn::provenAge). Without a proven age
 * the record says why, and no burn band is applied.
 */
class MercadoLivreFullAgeService
{
    private const CONTEXT = 'MercadoLivre';

    public function __construct(
        private readonly MercadoLivreFullApi $fullApi,
        private readonly MercadoLivreClient $client,
        private readonly ExtraDataService $extraDataService,
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    /** Stored record, or null when it was never read. @return array<string, mixed>|null */
    public function find(int $productId): ?array
    {
        $raw = $this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, MercadoLivreFullBurn::AGE_FIELD);
        $value = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($value) ? $value : null;
    }

    /** Burn stage already processed by the price worker and the burn reference price. @return array<string, mixed> */
    public function findState(int $productId): array
    {
        $raw = $this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, MercadoLivreFullBurn::STATE_FIELD);
        $value = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $state */
    public function storeState(int $productId, array $state): void
    {
        $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, MercadoLivreFullBurn::STATE_FIELD,
            MercadoLivreFullBurn::storable($state, false), 'text', 'mercadolivre');
    }

    /**
     * Reads the age again from Mercado Livre and stores it.
     *
     * @return array<string, mixed>
     */
    public function refresh(People $company, int $productId, string $itemId, bool $store = true): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $sellerId = (string) ($this->mercadoLivreService->getStoredIntegrationState($company)['user_id'] ?? '');
        $item = $itemId !== '' ? $this->client->getItem($itemId, $company) : null;
        if (!is_array($item)) {
            $record = ['proven' => false, 'reason' => 'item_not_found', 'item_id' => $itemId, 'read_at' => $now->format('c')];
        } else {
            $records = [];
            foreach (self::inventoryIds($item) as $inventoryId) {
                $records[] = MercadoLivreFullBurn::provenAge($this->fullApi->stockAge($company, $sellerId, $inventoryId) + ['inventory_id' => $inventoryId], $now);
            }
            $record = ['item_id' => $itemId] + MercadoLivreFullBurn::mergeAges($records, $now);
        }
        if ($store) {
            $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, MercadoLivreFullBurn::AGE_FIELD,
                MercadoLivreFullBurn::storable($record, true), 'text', 'mercadolivre');
        }

        return $record; // full record (with the per-inventory detail) for the command output; stored compact
    }

    /** @param array<string, mixed> $item @return list<string> inventory_ids of the listing (one per variation) */
    public static function inventoryIds(array $item): array
    {
        $ids = [];
        if (is_string($item['inventory_id'] ?? null) && MercadoLivreFull::validInventoryId($item['inventory_id'])) {
            $ids[] = $item['inventory_id'];
        }
        foreach (is_array($item['variations'] ?? null) ? $item['variations'] : [] as $variation) {
            if (is_array($variation) && is_string($variation['inventory_id'] ?? null) && MercadoLivreFull::validInventoryId($variation['inventory_id'])) {
                $ids[] = $variation['inventory_id'];
            }
        }

        return array_values(array_unique($ids));
    }
}
