<?php

namespace ControleOnline\Service\SupplierAutomation;

/**
 * Pure rules of the per-supplier price automation (ui-providers#14, api-platform-integration#576/#577).
 *
 * State lives in ONE company config ("supplier-automation", JSON) keyed by supplier people id:
 * {"<supplierId>": {"<source>": {"enabled": bool, "status": "active|inactive", "whatsapp_number": "5511...", "session": "company", "updated_at": "c"}}}
 * New sources are just another entry of SOURCES.
 */
final class SupplierAutomationRules
{
    public const CONFIG = 'supplier-automation';
    public const WHATSAPP = 'whatsapp';
    public const COMPRAS_PARAGUAI = 'comprasparaguai';
    /** WhatsApp session that reads the supplier messages/catalog unless told otherwise (open question of #577). */
    public const DEFAULT_SESSION = 'company';
    public const DEFAULT_COMPRAS_PARAGUAI_CATEGORIES = ['perfume'];

    /** source => requires the supplier WhatsApp number */
    public const SOURCES = [
        self::WHATSAPP => true,
        self::COMPRAS_PARAGUAI => false,
    ];

    public static function isSource(string $source): bool
    {
        return array_key_exists($source, self::SOURCES);
    }

    /** Digits only, BR numbers without country code get 55. Null when it cannot be a phone number. */
    public static function normalizeNumber(?string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $number) ?? '';
        if (in_array(strlen($digits), [10, 11], true)) {
            $digits = '55' . $digits;
        }

        return strlen($digits) >= 12 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * @param array<string, mixed> $map
     * @throws \InvalidArgumentException unknown source or missing/invalid WhatsApp number
     * @return array<string, mixed>
     */
    public static function activate(array $map, int $supplierId, string $source, ?string $whatsappNumber = null, ?string $session = null, ?\DateTimeInterface $now = null): array
    {
        if (!self::isSource($source)) {
            throw new \InvalidArgumentException('unknown_source');
        }
        $record = ['enabled' => true, 'status' => 'active', 'updated_at' => ($now ?? new \DateTimeImmutable())->format('c')];
        if (self::SOURCES[$source]) {
            $number = self::normalizeNumber($whatsappNumber);
            if ($number === null) {
                throw new \InvalidArgumentException('whatsapp_number_required');
            }
            $record['whatsapp_number'] = $number;
            $record['session'] = trim((string) $session) !== '' ? trim((string) $session) : self::DEFAULT_SESSION;
        }
        $map[(string) $supplierId][$source] = $record;

        return $map;
    }

    /** @param array<string, mixed> $map @return array<string, mixed> keeps the number so reactivating is one click */
    public static function deactivate(array $map, int $supplierId, string $source, ?\DateTimeInterface $now = null): array
    {
        if (!self::isSource($source)) {
            throw new \InvalidArgumentException('unknown_source');
        }
        $record = (array) ($map[(string) $supplierId][$source] ?? []);
        $record['enabled'] = false;
        $record['status'] = 'inactive';
        $record['updated_at'] = ($now ?? new \DateTimeImmutable())->format('c');
        $map[(string) $supplierId][$source] = $record;

        return $map;
    }

    /** @param array<string, mixed> $map @return list<array<string, mixed>> one entry per source, same shape as the integrations list */
    public static function status(array $map, int $supplierId): array
    {
        $items = [];
        foreach (self::SOURCES as $source => $needsNumber) {
            $record = (array) ($map[(string) $supplierId][$source] ?? []);
            $items[] = [
                'key' => $source,
                'connected' => !empty($record['enabled']),
                'status' => !empty($record['enabled']) ? 'active' : 'inactive',
                'requires_whatsapp_number' => $needsNumber,
                'whatsapp_number' => $record['whatsapp_number'] ?? null,
                'session' => $record['session'] ?? null,
                'updated_at' => $record['updated_at'] ?? null,
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $map @return list<int> suppliers with the source on (used by the collectors) */
    public static function activeSuppliers(array $map, string $source): array
    {
        $ids = [];
        foreach ($map as $supplierId => $sources) {
            if (!empty($sources[$source]['enabled'])) {
                $ids[] = (int) $supplierId;
            }
        }

        return $ids;
    }

    /**
     * Compras Paraguai is collected by the company routine (config comprasparaguai-quotes): it runs while at least one
     * supplier has it on. Categories are kept; an empty list gets the default so activation really collects.
     *
     * @param array<string, mixed> $settings @return array<string, mixed>
     */
    public static function comprasParaguaiSettings(array $settings, bool $anySupplierActive): array
    {
        $settings['enabled'] = $anySupplierActive;
        if ($anySupplierActive && empty($settings['categories'])) {
            $settings['categories'] = self::DEFAULT_COMPRAS_PARAGUAI_CATEGORIES;
        }

        return $settings;
    }
}
