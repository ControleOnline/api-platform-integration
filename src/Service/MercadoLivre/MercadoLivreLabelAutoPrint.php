<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the automatic shipping-label print: which shipments print by themselves and on which
 * printer. Flex/agency only (the label logistic types, never fulfillment), once per shipment (printed mark).
 */
final class MercadoLivreLabelAutoPrint
{
    public const TOGGLE_KEY = 'display-auto-print-product';
    public const PRINTER_KEY = 'printer';
    public const DEVICE_TYPE = 'DISPLAY';

    /** A shipment prints by itself when its label is released for the first time and was not printed yet. */
    public static function shouldPrint(array $shipment): bool
    {
        return MercadoLivreShipmentSummary::isPrintable($shipment)
            && (string) ($shipment['substatus'] ?? '') === 'ready_to_print'
            && empty($shipment['printed_at']);
    }

    /**
     * Printers of the display devices with the auto print toggle on and a printer set.
     *
     * @param list<array{type: string, configs: array}> $deviceConfigs
     * @return list<string> unique printer devices, in order
     */
    public static function printers(array $deviceConfigs): array
    {
        $printers = [];
        foreach ($deviceConfigs as $row) {
            if (strtoupper(trim((string) ($row['type'] ?? ''))) !== self::DEVICE_TYPE) {
                continue;
            }
            $configs = is_array($row['configs'] ?? null) ? $row['configs'] : [];
            if (!in_array($configs[self::TOGGLE_KEY] ?? null, [true, 1, '1', 'true'], true)) {
                continue;
            }
            $printer = trim((string) ($configs[self::PRINTER_KEY] ?? ''));
            if ($printer !== '') {
                $printers[$printer] = true;
            }
        }

        return array_keys($printers);
    }
}
