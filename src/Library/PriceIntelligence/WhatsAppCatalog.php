<?php

namespace ControleOnline\Library\PriceIntelligence;

/** Normalizes the products of a WhatsApp Business catalog, as the WhatsApp engine returns them (api-platform-integration#577). Pure. */
final class WhatsAppCatalog
{
    /** The engine reports prices in thousandths of the currency unit. */
    private const PRICE_DIVISOR = 1000;

    /** @return array<string, array<string, mixed>> visible products keyed by id, same price keys as the other supplier quotes */
    public static function normalize(array $products): array
    {
        $items = [];
        foreach ($products as $row) {
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '' || !empty($row['isHidden'])) {
                continue;
            }
            $currency = strtoupper(trim((string) ($row['currency'] ?? '')));
            $price = is_numeric($row['price'] ?? null) && (float) $row['price'] > 0 ? round((float) $row['price'] / self::PRICE_DIVISOR, 2) : null;
            $images = (array) ($row['imageUrls'] ?? []);
            $items[$id] = [
                'id' => $id,
                'name' => trim((string) ($row['name'] ?? '')),
                'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 500),
                'code' => trim((string) ($row['retailerId'] ?? '')),
                'price_brl' => $currency === '' || $currency === 'BRL' ? $price : null,
                'price_usd' => $currency === 'USD' ? $price : null,
                'currency' => $currency,
                'availability' => (string) ($row['availability'] ?? ''),
                'link' => (string) ($row['url'] ?? ''),
                'thumbnail' => (string) ($images['requested'] ?? $images['original'] ?? ''),
            ];
        }

        return $items;
    }
}
