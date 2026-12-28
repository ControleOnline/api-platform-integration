<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

/**
 * Pure rules to turn a Mercado Livre listing into a Shopee add_item payload (api-platform-integration#352).
 * Nothing here talks to a network or a database, so every rule is unit tested.
 */
final class ShopeeListingRules
{
    public const MAX_TITLE = 120;
    public const MAX_DESCRIPTION = 3000;
    public const MAX_IMAGES = 9;
    private const PACKAGE_PREFIXES = ['SELLER_PACKAGE_', 'PACKAGE_'];

    /**
     * Package weight (kg) and size (cm, integers) from the ML attributes SELLER_PACKAGE_* / PACKAGE_*.
     *
     * @param list<array<string, mixed>> $attributes ML item attributes
     * @return array{weight: float, length: int, width: int, height: int}|null null when anything is missing
     */
    public static function physical(array $attributes): ?array
    {
        $values = [];
        foreach ($attributes as $attribute) {
            $id = strtoupper((string) ($attribute['id'] ?? ''));
            foreach (self::PACKAGE_PREFIXES as $prefix) {
                if (str_starts_with($id, $prefix)) {
                    $key = substr($id, strlen($prefix));
                    if (in_array($key, ['WEIGHT', 'LENGTH', 'WIDTH', 'HEIGHT'], true) && !isset($values[$key])) {
                        $values[$key] = self::measure($attribute);
                    }
                }
            }
        }
        foreach (['WEIGHT', 'LENGTH', 'WIDTH', 'HEIGHT'] as $key) {
            if (empty($values[$key]) || $values[$key]['number'] <= 0) {
                return null;
            }
        }
        $kg = match ($values['WEIGHT']['unit']) {
            'mg' => $values['WEIGHT']['number'] / 1_000_000,
            'g' => $values['WEIGHT']['number'] / 1000,
            'kg' => $values['WEIGHT']['number'],
            'lb' => $values['WEIGHT']['number'] * 0.45359237,
            'oz' => $values['WEIGHT']['number'] * 0.0283495,
            default => null,
        };
        if ($kg === null) {
            return null;
        }
        $size = static fn (array $v): ?int => match ($v['unit']) {
            'mm' => (int) ceil($v['number'] / 10),
            'cm' => (int) ceil($v['number']),
            'm' => (int) ceil($v['number'] * 100),
            default => null,
        };
        $length = $size($values['LENGTH']);
        $width = $size($values['WIDTH']);
        $height = $size($values['HEIGHT']);
        if ($length === null || $width === null || $height === null) {
            return null;
        }

        return ['weight' => max(0.01, round($kg, 3)), 'length' => max(1, $length), 'width' => max(1, $width), 'height' => max(1, $height)];
    }

    /** @return array{number: float, unit: string}|null */
    private static function measure(array $attribute): ?array
    {
        $struct = $attribute['value_struct'] ?? null;
        if (is_array($struct) && isset($struct['number'])) {
            return ['number' => (float) $struct['number'], 'unit' => strtolower(trim((string) ($struct['unit'] ?? '')))];
        }
        if (preg_match('/^\s*([0-9]+(?:[.,][0-9]+)?)\s*([A-Za-z]+)\s*$/', (string) ($attribute['value_name'] ?? ''), $m) === 1) {
            return ['number' => (float) str_replace(',', '.', $m[1]), 'unit' => strtolower($m[2])];
        }

        return null;
    }

    public static function title(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);

        return mb_strlen($title) > self::MAX_TITLE ? rtrim(mb_substr($title, 0, self::MAX_TITLE)) : $title;
    }

    /** Plain text only (Shopee "normal" description), cut at the limit on a line or word boundary. */
    public static function description(string $text, string $fallbackTitle): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", strip_tags($text)));
        if (mb_strlen($text) < 20) {
            $text = trim($fallbackTitle . "\n" . $text);
        }
        if (mb_strlen($text) <= self::MAX_DESCRIPTION) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::MAX_DESCRIPTION);
        $break = max((int) mb_strrpos($cut, "\n"), (int) mb_strrpos($cut, ' '));

        return rtrim($break > self::MAX_DESCRIPTION - 300 ? mb_substr($cut, 0, $break) : $cut);
    }

    /**
     * Maps ML attributes onto the mandatory/optional attributes of a Shopee category by normalized name.
     *
     * @param list<array<string, mixed>> $shopeeAttributes get_attributes attribute_list
     * @param list<array<string, mixed>> $mlAttributes
     * @return array{list: list<array<string, mixed>>, missing: list<string>}
     */
    public static function attributes(array $shopeeAttributes, array $mlAttributes): array
    {
        $byName = [];
        foreach ($mlAttributes as $attribute) {
            $value = trim((string) ($attribute['value_name'] ?? ''));
            if ($value === '') {
                continue;
            }
            foreach ([(string) ($attribute['name'] ?? ''), (string) ($attribute['id'] ?? '')] as $name) {
                if (self::norm($name) !== '') {
                    $byName[self::norm($name)] ??= $value;
                }
            }
        }
        $list = [];
        $missing = [];
        foreach ($shopeeAttributes as $definition) {
            $id = (int) ($definition['attribute_id'] ?? 0);
            $mandatory = !empty($definition['is_mandatory']);
            $label = (string) ($definition['display_attribute_name'] ?? $definition['original_attribute_name'] ?? $id);
            $value = null;
            foreach ([(string) ($definition['original_attribute_name'] ?? ''), (string) ($definition['display_attribute_name'] ?? '')] as $name) {
                if ($value === null && isset($byName[self::norm($name)])) {
                    $value = $byName[self::norm($name)];
                }
            }
            $entry = $value !== null ? self::attributeValue($definition, $value) : null;
            if ($entry === null) {
                if ($mandatory) {
                    $missing[] = $label;
                }
                continue;
            }
            $list[] = ['attribute_id' => $id, 'attribute_value_list' => [$entry]];
        }

        return ['list' => $list, 'missing' => $missing];
    }

    /** @return array<string, mixed>|null */
    private static function attributeValue(array $definition, string $value): ?array
    {
        $options = is_array($definition['attribute_value_list'] ?? null) ? $definition['attribute_value_list'] : [];
        foreach ($options as $option) {
            foreach ([(string) ($option['original_value_name'] ?? ''), (string) ($option['display_value_name'] ?? '')] as $name) {
                if ($name !== '' && self::norm($name) === self::norm($value)) {
                    return ['value_id' => (int) ($option['value_id'] ?? 0), 'original_value_name' => (string) ($option['original_value_name'] ?? $name)];
                }
            }
        }
        $inputType = strtoupper((string) ($definition['input_type'] ?? ''));
        // Free text (and combo boxes that accept new values) take the ML value as is; a closed list needs a match.
        if ($options === [] || in_array($inputType, ['TEXT_FILED', 'TEXT_FIELD', 'COMBO_BOX'], true)) {
            return ['value_id' => 0, 'original_value_name' => mb_substr($value, 0, 100)];
        }

        return null;
    }

    public static function norm(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $text = $ascii !== false && $ascii !== '' ? $ascii : $text;

        return preg_replace('/[^a-z0-9]+/', '', $text) ?? '';
    }

    /** NCM (8 digits) from the ML attribute NCM when present. */
    public static function ncm(array $attributes): ?string
    {
        foreach ($attributes as $attribute) {
            if (strtoupper((string) ($attribute['id'] ?? '')) === 'NCM') {
                $digits = preg_replace('/\D+/', '', (string) ($attribute['value_name'] ?? ''));

                return strlen((string) $digits) === 8 ? $digits : null;
            }
        }

        return null;
    }

    /**
     * add_item payload. Images are already uploaded (ids). Returns the payload plus what blocks it.
     *
     * @param array{sku: string, title: string, description: string, price: float, stock: int, ml_attributes: list<array<string, mixed>>} $source
     * @param array{category_id: int, attributes: list<array<string, mixed>>, brands: list<array<string, mixed>>, brand_mandatory: bool, channels: list<array<string, mixed>>} $shopee
     * @param list<string> $imageIds
     * @return array{payload: array<string, mixed>, blocked: list<string>, warnings: list<string>}
     */
    public static function addItem(array $source, array $shopee, array $physical, array $imageIds): array
    {
        $blocked = [];
        $warnings = [];
        $mapped = self::attributes($shopee['attributes'], $source['ml_attributes']);
        foreach ($mapped['missing'] as $name) {
            $blocked[] = 'missing_attribute:' . $name;
        }
        $brand = self::brand($shopee['brands'], $source['ml_attributes'], (bool) $shopee['brand_mandatory']);
        if ($brand === null) {
            $blocked[] = 'missing_brand';
            $brand = ['brand_id' => 0, 'original_brand_name' => 'NoBrand'];
        }
        $channels = [];
        foreach ($shopee['channels'] as $channel) {
            if (!empty($channel['enabled']) && (int) ($channel['logistics_channel_id'] ?? 0) > 0) {
                $channels[] = ['logistic_id' => (int) $channel['logistics_channel_id'], 'enabled' => true];
            }
        }
        if ($channels === []) {
            $blocked[] = 'no_logistics_channel_enabled';
        }
        $payload = [
            'item_name' => self::title($source['title']),
            'description' => self::description($source['description'], $source['title']),
            'description_type' => 'normal',
            'item_sku' => $source['sku'],
            'original_price' => round($source['price'], 2),
            'normal_stock' => max(0, $source['stock']),
            'category_id' => $shopee['category_id'],
            'item_status' => 'NORMAL',
            'condition' => 'NEW',
            'weight' => $physical['weight'],
            'dimension' => ['package_length' => $physical['length'], 'package_width' => $physical['width'], 'package_height' => $physical['height']],
            'image' => ['image_id_list' => array_slice($imageIds, 0, self::MAX_IMAGES)],
            'logistic_info' => $channels,
            'attribute_list' => $mapped['list'],
            'brand' => $brand,
            'pre_order' => ['is_pre_order' => false],
        ];
        $ncm = self::ncm($source['ml_attributes']);
        if ($ncm !== null) {
            $payload['tax_info'] = ['ncm' => $ncm];
        } else {
            $warnings[] = 'no_ncm_tax_info';
        }

        return ['payload' => $payload, 'blocked' => $blocked, 'warnings' => $warnings];
    }

    /** @return array{brand_id: int, original_brand_name: string}|null null = a brand is required and none matches */
    private static function brand(array $brands, array $mlAttributes, bool $mandatory): ?array
    {
        $name = '';
        foreach ($mlAttributes as $attribute) {
            if (strtoupper((string) ($attribute['id'] ?? '')) === 'BRAND') {
                $name = trim((string) ($attribute['value_name'] ?? ''));
            }
        }
        if ($name !== '') {
            foreach ($brands as $brand) {
                if (self::norm((string) ($brand['original_brand_name'] ?? $brand['display_brand_name'] ?? '')) === self::norm($name)) {
                    return ['brand_id' => (int) $brand['brand_id'], 'original_brand_name' => (string) ($brand['original_brand_name'] ?? $name)];
                }
            }
        }

        return $mandatory ? null : ['brand_id' => 0, 'original_brand_name' => 'NoBrand'];
    }
}
