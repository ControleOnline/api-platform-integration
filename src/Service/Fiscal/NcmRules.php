<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fiscal;

/**
 * Pure rules of the product NCM (api-platform-integration#611). No database, no network.
 *
 * - The main source of a product NCM is the purchase NF-e (the supplier states the NCM of every item);
 *   the NCM of the Mercado Livre listing is only a support/check. When both exist and differ the
 *   product goes to the review list and nothing is overwritten.
 * - Publishing a product on a channel requires an NCM.
 */
final class NcmRules
{
    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_ML = 'ml';

    public const GROUP_FILLED_PURCHASE = 'filled_purchase';
    public const GROUP_FILLED_ML = 'filled_ml';
    public const GROUP_DIVERGENT = 'divergent';
    public const GROUP_NO_SOURCE = 'no_source';
    public const GROUP_ALREADY_SET = 'already_set';

    /** Digits of an NCM; null unless it has exactly 8 digits (and is not all zeros). */
    public static function normalize(mixed $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '');
        if (strlen($digits) !== 8 || $digits === '00000000') {
            return null;
        }

        return $digits;
    }

    /** "1234.56.78" for display. */
    public static function format(string $ncm): string
    {
        return strlen($ncm) === 8 ? substr($ncm, 0, 4) . '.' . substr($ncm, 4, 2) . '.' . substr($ncm, 6, 2) : $ncm;
    }

    /**
     * Items of a purchase NF-e XML: supplier code (cProd), GTIN (cEAN/cEANTrib), description, NCM, quantity.
     * Items without a valid NCM are returned with ncm = null. GTINs without digits ("SEM GTIN") are empty.
     *
     * @return list<array{cProd: string, gtin: string, xProd: string, ncm: ?string, qty: float}>
     */
    public static function purchaseItems(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$document instanceof \SimpleXMLElement) {
            return [];
        }
        $items = [];
        foreach ($document->xpath('//*[local-name()="det"]/*[local-name()="prod"]') ?: [] as $prod) {
            $field = static function (string $name) use ($prod): string {
                $found = $prod->xpath('*[local-name()="' . $name . '"]');

                return $found ? trim((string) $found[0]) : '';
            };
            $gtin = '';
            foreach (['cEAN', 'cEANTrib'] as $name) {
                $digits = (string) preg_replace('/\D+/', '', $field($name));
                if (strlen($digits) >= 8) {
                    $gtin = $digits;
                    break;
                }
            }
            $items[] = [
                'cProd' => $field('cProd'),
                'gtin' => $gtin,
                'xProd' => $field('xProd'),
                'ncm' => self::normalize($field('NCM')),
                'qty' => (float) $field('qCom'),
            ];
        }

        return $items;
    }

    /** GTIN without leading zeros, to compare EAN-13 with GTIN-14 or UPC stored with different padding. */
    public static function gtinKey(string $gtin): string
    {
        return ltrim((string) preg_replace('/\D+/', '', $gtin), '0');
    }

    /**
     * Group of a product without NCM in the ERP, given the NCM found in the purchase NF-e and in the
     * Mercado Livre listing. Divergent = both found and different (review list, nothing written).
     *
     * @return array{group: string, ncm: ?string}
     */
    public static function decide(?string $purchaseNcm, ?string $mlNcm, string $source = 'purchase,ml'): array
    {
        $sources = array_map('trim', explode(',', $source));
        $purchase = in_array(self::SOURCE_PURCHASE, $sources, true) ? self::normalize($purchaseNcm) : null;
        $ml = in_array(self::SOURCE_ML, $sources, true) ? self::normalize($mlNcm) : null;
        if ($purchase !== null && $ml !== null && $purchase !== $ml) {
            return ['group' => self::GROUP_DIVERGENT, 'ncm' => null];
        }
        if ($purchase !== null) {
            return ['group' => self::GROUP_FILLED_PURCHASE, 'ncm' => $purchase];
        }
        if ($ml !== null) {
            return ['group' => self::GROUP_FILLED_ML, 'ncm' => $ml];
        }

        return ['group' => self::GROUP_NO_SOURCE, 'ncm' => null];
    }

    /**
     * The two candidates kept on the review list ("nfe:<ncm>;ml:<ncm>"); a missing or invalid side is null.
     *
     * @return array{nfe: ?string, ml: ?string}
     */
    public static function reviewCandidates(string $review): array
    {
        $out = ['nfe' => null, 'ml' => null];
        foreach (explode(';', $review) as $part) {
            [$key, $value] = array_pad(explode(':', $part, 2), 2, '');
            $key = trim($key);
            if (array_key_exists($key, $out)) {
                $out[$key] = self::normalize($value);
            }
        }

        return $out;
    }

    /**
     * NCM approved by the operator for a product on the review list: either an explicit NCM or one side of the
     * divergence ($accept = "nfe" | "ml"). Null when nothing valid was chosen, or when both are given and differ.
     */
    public static function resolveReview(string $review, ?string $ncm, ?string $accept): ?string
    {
        $hasExplicit = $ncm !== null && trim($ncm) !== '';
        $explicit = $hasExplicit ? self::normalize($ncm) : null;
        if ($hasExplicit && $explicit === null) {
            return null;
        }
        $picked = null;
        if ($accept !== null && trim($accept) !== '') {
            $picked = self::reviewCandidates($review)[trim($accept)] ?? null;
            if ($picked === null) {
                return null;
            }
        }
        if ($explicit !== null && $picked !== null && $explicit !== $picked) {
            return null;
        }

        return $explicit ?? $picked;
    }

    /**
     * NCM carried by a listing payload: item.ncm, item.fiscal_information.ncm or item.tax_information.ncm
     * (accepted spellings of the same field). Null when absent or invalid.
     *
     * @param array<string, mixed> $item
     */
    public static function fromListing(array $item): ?string
    {
        foreach ([$item['ncm'] ?? null, $item['fiscal_information']['ncm'] ?? null, $item['tax_information']['ncm'] ?? null] as $candidate) {
            $ncm = self::normalize($candidate);
            if ($ncm !== null) {
                return $ncm;
            }
        }

        return null;
    }

    /** The listing payload without the ERP-only fiscal keys, which Mercado Livre would reject on /items. @param array<string, mixed> $item @return array<string, mixed> */
    public static function stripFromListing(array $item): array
    {
        unset($item['ncm'], $item['fiscal_information'], $item['tax_information']);

        return $item;
    }

    /**
     * Fiscal entry to send to Mercado Livre for a new NCM: the current entry (kept as is) with only
     * tax_information.ncm replaced. Without a current entry, a minimal one for the SKU.
     *
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    public static function fiscalPayload(?array $current, string $sku, string $title, string $ncm): array
    {
        $entry = $current ?? ['sku' => $sku, 'title' => $title, 'type' => 'single', 'tax_information' => []];
        $entry['tax_information'] = array_merge(is_array($entry['tax_information'] ?? null) ? $entry['tax_information'] : [], ['ncm' => $ncm]);

        return $entry;
    }

    /**
     * @param array{supplier: array<string, string>, gtin: array<string, string>} $purchase
     * @param list<string> $supplierSkus "<supplier people id>|<supplier sku>"
     * @param list<string> $gtins
     */
    public static function purchaseNcm(int $productId, array $purchase, array $supplierSkus, array $gtins): ?string
    {
        $found = [];
        foreach ($supplierSkus as $key) {
            if (isset($purchase['supplier'][$key])) {
                $found[$purchase['supplier'][$key]] = true;
            }
        }
        foreach ($gtins as $gtin) {
            if (isset($purchase['gtin'][NcmRules::gtinKey($gtin)])) {
                $found[$purchase['gtin'][NcmRules::gtinKey($gtin)]] = true;
            }
        }

        // Two different NCMs for the same product inside the notes: not safe to pick one.
        return count($found) === 1 ? (string) array_key_first($found) : null;
    }
}
