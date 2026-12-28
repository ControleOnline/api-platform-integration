<?php

namespace ControleOnline\Service\MercadoLivre;

/** Operator groups of mercadolivre:products:merge-duplicates --group (api-platform-integration#589). */
final class MercadoLivreMergeForcedGroups
{
    /**
     * Keeps, from each operator group, only products linked to a listing; groups left with fewer than two are dropped.
     *
     * @param list<list<int>> $groups
     * @param list<int>       $linked
     * @return array<string, list<int>>
     */
    public static function keys(array $groups, array $linked): array
    {
        $out = [];
        foreach ($groups as $i => $group) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $group), static fn (int $id): bool => in_array($id, $linked, true))));
            if (count($ids) > 1) {
                $out['group:' . $i] = $ids;
            }
        }

        return $out;
    }
}
