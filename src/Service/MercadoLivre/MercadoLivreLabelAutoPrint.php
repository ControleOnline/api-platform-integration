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

    /** A shipment released more than this long ago is left alone when Mercado Livre already shows it printed. */
    public const RELEASE_WINDOW_SECONDS = 6 * 3600;

    /**
     * A shipment prints by itself when its label is released for the first time and was not printed here yet.
     * `ready_to_print` is always enough. `printed` on Mercado Livre also counts when this system saw the release
     * (`released_at`, recent): the label cache downloads the label on the webhook and Mercado Livre flips the
     * substatus to `printed` before the 2-minute routine runs (28/12 21:01, the owner had to click).
     */
    public static function shouldPrint(array $shipment, ?int $now = null): bool
    {
        if (!MercadoLivreShipmentSummary::isPrintable($shipment) || !empty($shipment['printed_at'])) {
            return false;
        }
        if ((string) ($shipment['substatus'] ?? '') === 'ready_to_print') {
            return true;
        }
        $releasedAt = strtotime((string) ($shipment['released_at'] ?? ''));

        return $releasedAt !== false && (($now ?? time()) - $releasedAt) <= self::RELEASE_WINDOW_SECONDS;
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
