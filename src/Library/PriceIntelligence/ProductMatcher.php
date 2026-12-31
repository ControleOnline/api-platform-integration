<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Decides whether a marketplace title is the same product as a supplier item (api-platform-integration#604). Pure.
 * Conservative on purpose: a different volume/capacity is a different product, and most words of the supplier name
 * must appear in the title. A false match would suggest buying something that does not sell at that price.
 */
final class ProductMatcher
{
    public const THRESHOLD = 0.8;
    private const STOP = ['de', 'da', 'do', 'para', 'com', 'e', 'the', 'for', 'original', 'novo', 'nova'];
    private const UNIT = '/(\d+(?:[.,]\d+)?)\s*(ml|gb|tb|mah|kg|g|l|w|pol)\b/';

    public static function fold(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        return strtr($text, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
    }

    /** @return list<string> sorted "100ml"-like quantities of a name */
    public static function quantities(string $name): array
    {
        preg_match_all(self::UNIT, self::fold($name), $matches, PREG_SET_ORDER);
        $found = [];
        foreach ($matches as $match) {
            $found[str_replace(',', '.', $match[1]) . $match[2]] = true;
        }
        ksort($found);

        return array_keys($found);
    }

    /** @return list<string> */
    public static function tokens(string $name): array
    {
        $text = preg_replace(self::UNIT, ' ', self::fold($name)) ?? '';
        $words = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_diff($words, self::STOP)));
    }

    /** 0..1: share of the supplier words present in the title; 0 when the quantities differ or a "kit/refil" only shows up in the title. */
    public static function score(string $supplierName, string $title): float
    {
        $mine = self::tokens($supplierName);
        $theirs = self::tokens($title);
        if ($mine === []) {
            return 0.0;
        }
        $wanted = self::quantities($supplierName);
        if ($wanted !== [] && $wanted !== self::quantities($title)) {
            return 0.0;
        }
        foreach (['kit', 'refil', 'decant', 'amostra', 'capa', 'pelicula', 'usado', 'tester'] as $word) {
            if (in_array($word, $theirs, true) !== in_array($word, $mine, true)) {
                return 0.0;
            }
        }

        return round(count(array_intersect($mine, $theirs)) / count($mine), 4);
    }

    public static function matches(string $supplierName, string $title): bool
    {
        return self::score($supplierName, $title) >= self::THRESHOLD;
    }
}
