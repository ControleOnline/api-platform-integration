<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Service\ComprasParaguai\ComprasParaguaiQuoteService;

/** Flattens the supplier quote orders of a company into one list of items with a stable "ref" (api-platform-integration#604). */
class SupplierItems
{
    public function __construct(private readonly OrderQuoteStore $store)
    {
    }

    /** @return list<array<string, mixed>> */
    public function of(int $companyId, ?string $source = null, ?string $search = null): array
    {
        $items = [];
        // Only the supplier apps: the company's ordinary sales quotes share the order type and are never read here.
        $orders = [];
        foreach ([OrderQuoteStore::APP_COMPRAS_PARAGUAI, OrderQuoteStore::APP_WHATSAPP] as $app) {
            if ($source === null || $source === $app) {
                $orders = [...$orders, ...$this->store->all($companyId, OrderQuoteStore::TYPE_QUOTE, $app)];
            }
        }
        foreach ($orders as $order) {
            $isParaguay = $order['app'] === OrderQuoteStore::APP_COMPRAS_PARAGUAI;
            $key = $isParaguay ? ComprasParaguaiQuoteService::KEY : WhatsAppCatalogService::KEY;
            $quote = (array) ($order['info'][$key] ?? []);
            foreach ((array) ($quote['items'] ?? []) as $item) {
                if ($search !== null && $search !== '' && mb_stripos((string) ($item['name'] ?? ''), $search) === false) {
                    continue;
                }
                $ref = $order['app'] . ':' . ($isParaguay ? '' : ($quote['supplier_id'] ?? 0) . ':') . $item['id'];
                if (isset($item['link']) && $isParaguay && str_starts_with((string) $item['link'], '/')) {
                    $item['link'] = 'https://www.comprasparaguai.com.br' . $item['link'];
                }
                $items[$ref] = $item + [
                    'ref' => $ref,
                    'source' => $order['app'],
                    'order_id' => $order['id'],
                    'supplier_id' => $quote['supplier_id'] ?? null,
                    'category' => $quote['category'] ?? '',
                    'delivers_in_brazil' => $quote['delivers_in_brazil'] ?? null,
                    // Compras Paraguai is bought across the border; a WhatsApp supplier sells inside Brazil.
                    'imported' => $isParaguay,
                    'collected_at' => $quote['refreshed_at'] ?? null,
                ];
            }
        }

        return array_values($items);
    }
}
