<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre catalog competition (api-platform-integration#413).
 *
 * Source: GET /items/{item_id}/price_to_win?siteId=MLB&version=v2 (status winning | competing | sharing_first_place |
 * listed, price_to_win, winner, boosts, visit_share) and GET /products/{catalog_product_id}/items (offers of the other
 * sellers of the catalog product). A listing without that data is "no_data" ("sem dados de concorrência"), never
 * "winning": missing data is not a win.
 */
final class MercadoLivrePriceToWin
{
    public const WINNING = 'winning';
    public const COMPETING = 'competing';
    public const SHARING = 'sharing_first_place';
    public const NO_DATA = 'no_data';

    public const KNOWN_STATUSES = [self::WINNING, self::COMPETING, self::SHARING];

    /** Statuses of the filter/summary, in the order the screen shows them. */
    public const SUMMARY_ORDER = [self::COMPETING, self::SHARING, self::WINNING, self::NO_DATA];

    /**
     * Normalizes the price_to_win answer of one listing. $body null/empty/unknown status = no_data.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    public static function normalize(?array $body, string $itemId, ?float $ourPrice = null, ?string $noDataReason = null): array
    {
        $raw = strtolower(trim((string) ($body['status'] ?? '')));
        $status = in_array($raw, self::KNOWN_STATUSES, true) ? $raw : self::NO_DATA;
        $current = self::money($body['current_price'] ?? null) ?? $ourPrice;
        $toWin = $status === self::NO_DATA ? null : self::money($body['price_to_win'] ?? null);
        $winner = is_array($body['winner'] ?? null) ? $body['winner'] : [];

        $result = [
            'item_id' => $itemId,
            'status' => $status,
            'losing' => $status === self::COMPETING,
            'raw_status' => $raw !== '' ? $raw : null,
            'our_price' => $current,
            'price_to_win' => $toWin,
            'difference' => null,
            'difference_pct' => null,
            'best_competitor' => $status === self::NO_DATA ? null : self::competitor($winner),
            'boosts' => $status === self::NO_DATA ? [] : self::boosts($body['boosts'] ?? null),
            'visit_share' => isset($body['visit_share']) && is_string($body['visit_share']) ? $body['visit_share'] : null,
            'competitors_sharing_first_place' => isset($body['competitors_sharing_first_place']) && is_numeric($body['competitors_sharing_first_place'])
                ? (int) $body['competitors_sharing_first_place'] : null,
            'no_data_reason' => $status === self::NO_DATA ? ($noDataReason ?? ($raw !== '' ? 'status_' . $raw : 'no_price_to_win')) : null,
        ];

        // How much the price has to drop to win: only meaningful while the listing is losing.
        if ($status === self::COMPETING && $current !== null && $toWin !== null) {
            $result['difference'] = round($current - $toWin, 2);
            $result['difference_pct'] = $current > 0 ? round(($current - $toWin) / $current * 100, 2) : null;
        }

        return $result;
    }

    /** @param array<string, mixed> $winner */
    private static function competitor(array $winner): ?array
    {
        $price = self::money($winner['price'] ?? null);
        if ($price === null && ($winner['item_id'] ?? '') === '') {
            return null;
        }

        return array_filter([
            'item_id' => isset($winner['item_id']) ? (string) $winner['item_id'] : null,
            'price' => $price,
            'free_shipping' => array_key_exists('free_shipping', $winner) ? (bool) $winner['free_shipping'] : null,
            'boosts' => self::boosts($winner['boosts'] ?? null),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Opportunity/boost conditions ("boosted", "opportunity"...): id, status (winner | opportunity | ...) and text.
     *
     * @return list<array{id: string, status: ?string, description: ?string}>
     */
    private static function boosts(mixed $boosts): array
    {
        $list = [];
        foreach (is_array($boosts) ? array_slice($boosts, 0, 20) : [] as $boost) {
            if (is_array($boost) && ($boost['id'] ?? '') !== '') {
                $list[] = [
                    'id' => (string) $boost['id'],
                    'status' => isset($boost['status']) ? (string) $boost['status'] : null,
                    'description' => isset($boost['description']) ? mb_substr((string) $boost['description'], 0, 200) : null,
                ];
            } elseif (is_string($boost) && $boost !== '') {
                $list[] = ['id' => $boost, 'status' => null, 'description' => null];
            }
        }

        return $list;
    }

    /**
     * Offers of the catalog product (GET /products/{id}/items), cheapest first, with our own offer marked.
     *
     * @param array<string, mixed>|null $body
     * @return array{offers: list<array<string, mixed>>, total: int, our_position: ?int, cheapest_price: ?float}
     */
    public static function offers(?array $body, ?string $ourItemId = null, ?string $sellerId = null): array
    {
        $offers = [];
        foreach ((array) ($body['results'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $price = self::money($row['price'] ?? null);
            if ($price === null) {
                continue;
            }
            $itemId = (string) ($row['item_id'] ?? $row['id'] ?? '');
            $seller = isset($row['seller_id']) ? (string) $row['seller_id'] : null;
            $offers[] = array_filter([
                'item_id' => $itemId !== '' ? $itemId : null,
                'seller_id' => $seller,
                'price' => $price,
                'currency_id' => isset($row['currency_id']) ? (string) $row['currency_id'] : null,
                'condition' => isset($row['condition']) ? (string) $row['condition'] : null,
                'free_shipping' => isset($row['shipping']) && is_array($row['shipping']) && array_key_exists('free_shipping', $row['shipping'])
                    ? (bool) $row['shipping']['free_shipping'] : null,
                'logistic_type' => isset($row['shipping']['logistic_type']) ? (string) $row['shipping']['logistic_type'] : null,
                'official_store' => !empty($row['official_store_id']),
                'own' => ($ourItemId !== null && $ourItemId !== '' && $itemId === $ourItemId)
                    || ($sellerId !== null && $sellerId !== '' && $seller === $sellerId),
            ], static fn (mixed $value): bool => $value !== null);
        }
        usort($offers, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);

        $position = null;
        foreach ($offers as $index => $offer) {
            if (!empty($offer['own'])) {
                $position = $index + 1;
                break;
            }
        }

        return [
            'offers' => array_slice($offers, 0, 50),
            'total' => count($offers),
            'our_position' => $position,
            'cheapest_price' => $offers[0]['price'] ?? null,
        ];
    }

    /**
     * Counts per status for the screen filter and the report. Every status is present, even with zero.
     *
     * @param list<array<string, mixed>> $items normalized rows
     * @return array<string, int>
     */
    public static function summarize(array $items): array
    {
        $summary = array_fill_keys(self::SUMMARY_ORDER, 0);
        foreach ($items as $item) {
            $status = (string) ($item['status'] ?? self::NO_DATA);
            $summary[in_array($status, self::SUMMARY_ORDER, true) ? $status : self::NO_DATA]++;
        }
        $summary['total'] = count($items);

        return $summary;
    }

    /**
     * Orders rows for the report: losing first, by the biggest gap to win; then the other statuses; no data last.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function sortForReport(array $items): array
    {
        $rank = array_flip(self::SUMMARY_ORDER);
        usort($items, static function (array $a, array $b) use ($rank): int {
            $byStatus = ($rank[$a['status'] ?? self::NO_DATA] ?? 99) <=> ($rank[$b['status'] ?? self::NO_DATA] ?? 99);
            if ($byStatus !== 0) {
                return $byStatus;
            }

            return ($b['difference'] ?? 0) <=> ($a['difference'] ?? 0) ?: strcmp((string) ($a['item_id'] ?? ''), (string) ($b['item_id'] ?? ''));
        });

        return $items;
    }

    /**
     * True when the listing just started to lose (was winning/sharing/no data, now competing), for the ERP notice.
     * The very first reading (no previous one) is not a transition.
     *
     * @param array<string, mixed>|null $previous
     * @param array<string, mixed> $current
     */
    public static function startedLosing(?array $previous, array $current): bool
    {
        return $previous !== null
            && ($current['status'] ?? null) === self::COMPETING
            && ($previous['status'] ?? null) !== self::COMPETING;
    }

    private static function money(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }
}
