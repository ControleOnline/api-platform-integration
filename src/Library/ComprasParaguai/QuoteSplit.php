<?php

namespace ControleOnline\Library\ComprasParaguai;

/** The owner rule of api-platform-integration#576: two quotes per category, one for items delivered in Brazil and one for the rest. */
final class QuoteSplit
{
    public const DELIVERS = 'br';
    public const NOT_DELIVERS = 'nobr';

    /**
     * @param list<array<string, mixed>> $items normalized by ComprasParaguaiClient
     * @return array{br: array<string, array<string, mixed>>, nobr: array<string, array<string, mixed>>} items keyed by supplier id
     */
    public static function split(array $items): array
    {
        $groups = [self::DELIVERS => [], self::NOT_DELIVERS => []];
        foreach ($items as $item) {
            $groups[$item['delivers_in_brazil'] ? self::DELIVERS : self::NOT_DELIVERS][(string) $item['id']] = $item;
        }

        return $groups;
    }

    public static function externalCode(string $slug, string $group): string
    {
        $code = 'cp-' . $slug . '-' . $group;

        return strlen($code) <= 50 ? $code : 'cp-' . substr(md5($slug), 0, 12) . '-' . $group;
    }

    public static function label(string $slug, string $group): string
    {
        return sprintf('Compras Paraguai %s - %s', $slug, $group === self::DELIVERS ? 'Entrega no Brasil' : 'Não entrega no Brasil');
    }

    /**
     * Merges a fresh collection into the stored items: keeps the previous price when it changed, drops items that left the category.
     *
     * @param array<string, array<string, mixed>> $stored
     * @param array<string, array<string, mixed>> $fresh
     * @return array{items: array<string, array<string, mixed>>, added: int, changed: int, removed: int}
     */
    public static function merge(array $stored, array $fresh, string $now): array
    {
        $added = $changed = 0;
        $items = [];
        foreach ($fresh as $id => $item) {
            $old = $stored[$id] ?? null;
            if ($old === null) {
                $added++;
            } elseif (($old['price_brl'] ?? null) !== $item['price_brl'] || ($old['price_usd'] ?? null) !== $item['price_usd']) {
                $changed++;
                $item['previous_price_brl'] = $old['price_brl'] ?? null;
                $item['price_changed_at'] = $now;
            } else {
                $item['previous_price_brl'] = $old['previous_price_brl'] ?? null;
                $item['price_changed_at'] = $old['price_changed_at'] ?? null;
            }
            $items[(string) $id] = $item;
        }

        return ['items' => $items, 'added' => $added, 'changed' => $changed, 'removed' => count(array_diff_key($stored, $fresh))];
    }
}
