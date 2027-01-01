<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

/**
 * Pure resolution of the Amazon productType and brand of an ERP product (api-platform-integration#613).
 *
 * productType, first match wins:
 *   1. explicit override of the product (extra data Amazon/Product "product_type");
 *   2. company map (config "amazon-product-type-map", JSON object): keys are Mercado Livre category ids
 *      ("MLB1234") or category names, values are Amazon productTypes; checked from the leaf category up to the root;
 *   3. built-in keyword table (DEFAULT_PRODUCT_TYPES) over the ML category names, leaf first;
 *   4. company default (config "amazon-default-product-type").
 * Nothing matching = null, so the builder keeps reporting no_product_type (a type is never guessed from the title).
 * A company map value "" or "-" disables a category explicitly (it stops the lookup with no type).
 *
 * brand, first non-empty wins: product brand (extra data "brand"/"marca"), the ML listing BRAND attribute,
 * company default (config "amazon-default-brand"). Nothing = null, so no_brand stays.
 */
final class AmazonSpAttributeResolver
{
    public const CONFIG_PRODUCT_TYPE_MAP = 'amazon-product-type-map';

    /**
     * Keyword (lower case, no accents, matched inside the ML category name) => Amazon productType.
     * Ordered from specific to generic; the first keyword found in the leaf category wins, then its parents.
     * The definition of the type is still checked online (definitions API + VALIDATION_PREVIEW) before publishing,
     * and the company map always wins over this table.
     */
    public const DEFAULT_PRODUCT_TYPES = [
        'fone de ouvido' => 'HEADPHONES',
        'fones de ouvido' => 'HEADPHONES',
        'headset' => 'HEADPHONES',
        'cabo' => 'CABLE_OR_ADAPTER',
        'adaptador' => 'CABLE_OR_ADAPTER',
        'caixa de som' => 'SPEAKERS',
        'caixas de som' => 'SPEAKERS',
        'lanterna' => 'FLASHLIGHT',
        'pilha' => 'BATTERY',
        'bateria' => 'BATTERY',
        'chave de fenda' => 'SCREWDRIVER',
        'chaves de fenda' => 'SCREWDRIVER',
        'parafusadeira' => 'SCREWDRIVER',
        'chave inglesa' => 'WRENCH',
        'chaves combinadas' => 'WRENCH',
        'chave combinada' => 'WRENCH',
        'alicate' => 'PLIERS',
        'martelo' => 'HAMMER',
        'furadeira' => 'DRILL',
        'serra' => 'SAW',
        'pecas automotivas' => 'AUTO_PART',
        'autopecas' => 'AUTO_PART',
        'acessorios para veiculos' => 'AUTO_ACCESSORY',
        'ferramentas manuais' => 'HAND_TOOLS',
        'ferramenta' => 'HAND_TOOLS',
    ];

    /**
     * @param list<array{id?: string|null, name?: string|null}> $categoryPath ML categories from root to leaf
     * @param array<string, mixed> $map company map (ML category id or name => productType)
     * @return array{value: string, source: string}|null
     */
    public static function productType(?string $override, array $categoryPath, array $map, string $companyDefault = ''): ?array
    {
        $override = trim((string) $override);
        if ($override !== '') {
            return ['value' => strtoupper($override), 'source' => 'product'];
        }
        $leafFirst = array_reverse(array_values(array_filter($categoryPath, 'is_array')));
        $byId = [];
        $byName = [];
        foreach ($map as $key => $type) {
            if (!is_scalar($type)) {
                continue;
            }
            $key = trim((string) $key);
            if (preg_match('/^ML[A-Z]\d+$/i', $key)) {
                $byId[strtoupper($key)] = trim((string) $type);
            } elseif ($key !== '') {
                $byName[self::norm($key)] = trim((string) $type);
            }
        }
        foreach ($leafFirst as $category) {
            $id = strtoupper(trim((string) ($category['id'] ?? '')));
            $name = self::norm((string) ($category['name'] ?? ''));
            $type = $id !== '' && array_key_exists($id, $byId) ? $byId[$id] : ($name !== '' && array_key_exists($name, $byName) ? $byName[$name] : null);
            if ($type !== null) {
                return in_array($type, ['', '-'], true) ? null : ['value' => strtoupper($type), 'source' => 'company_map'];
            }
        }
        foreach ($leafFirst as $category) {
            $name = self::norm((string) ($category['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            foreach (self::DEFAULT_PRODUCT_TYPES as $keyword => $type) {
                if (preg_match('/(^|\W)' . preg_quote($keyword, '/') . '/u', $name)) {
                    return ['value' => $type, 'source' => 'default_table'];
                }
            }
        }
        $companyDefault = trim($companyDefault);

        return $companyDefault !== '' ? ['value' => strtoupper($companyDefault), 'source' => 'company_default'] : null;
    }

    /**
     * @param list<array<string, mixed>> $mlAttributes ML listing attributes, raw ({id, value_name}) or stored ({id, value})
     * @return array{value: string, source: string}|null
     */
    public static function brand(?string $productBrand, array $mlAttributes, string $companyDefault = ''): ?array
    {
        $productBrand = trim((string) $productBrand);
        if ($productBrand !== '') {
            return ['value' => $productBrand, 'source' => 'product'];
        }
        foreach ($mlAttributes as $attribute) {
            if (is_array($attribute) && strtoupper(trim((string) ($attribute['id'] ?? ''))) === 'BRAND') {
                $value = trim((string) ($attribute['value_name'] ?? $attribute['value'] ?? ''));
                if ($value !== '') {
                    return ['value' => $value, 'source' => 'mercadolivre'];
                }
            }
        }
        $companyDefault = trim($companyDefault);

        return $companyDefault !== '' ? ['value' => $companyDefault, 'source' => 'company_default'] : null;
    }

    /**
     * Company map from the config value (JSON object); anything else is an empty map.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $config): array
    {
        if (is_string($config)) {
            $config = json_decode($config, true);
        }

        return is_array($config) ? $config : [];
    }

    private static function norm(string $value): string
    {
        // Locale-independent accent folding (iconv TRANSLIT depends on the host locale).
        $value = strtr(mb_strtolower(trim($value)), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
    }
}
