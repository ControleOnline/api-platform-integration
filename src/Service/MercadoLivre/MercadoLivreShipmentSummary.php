<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure helpers for Mercado Livre shipments: the summary kept on the order, which logistic types print a
 * label here, and how a scanned label code maps back to a shipment.
 */
final class MercadoLivreShipmentSummary
{
    public const ORDER_KEY = 'MercadoLivreShipment';

    /** Flex, agency drop-off and collection print a label here; fulfillment (Full) never does. */
    public const LABEL_LOGISTIC_TYPES = ['self_service', 'xd_drop_off', 'cross_docking', 'drop_off'];

    public const MODE_LABELS = [
        'self_service' => 'Flex',
        'xd_drop_off' => 'Agência',
        'cross_docking' => 'Coleta',
        'drop_off' => 'Correios',
    ];

    public static function fromRemote(string $shipmentId, ?array $remote, array $current = []): array
    {
        $logistic = is_array($remote['logistic'] ?? null) ? $remote['logistic'] : [];
        $leadTime = is_array($remote['lead_time'] ?? null) ? $remote['lead_time'] : [];
        $handling = is_array($leadTime['estimated_handling_limit'] ?? null) ? $leadTime['estimated_handling_limit'] : [];

        $logisticType = (string) ($logistic['type'] ?? $remote['logistic_type'] ?? $current['logistic_type'] ?? '');

        $summary = [
            'id' => $shipmentId,
            'mode' => (string) ($logistic['mode'] ?? $remote['mode'] ?? $current['mode'] ?? ''),
            'logistic_type' => $logisticType,
            'status' => (string) ($remote['status'] ?? $current['status'] ?? ''),
            // An answer without substatus clears it: the old one used to stick (`delivered` + `out_for_delivery`).
            'substatus' => is_array($remote) && array_key_exists('substatus', $remote)
                ? (string) ($remote['substatus'] ?? '')
                : (string) ($current['substatus'] ?? ''),
            'handling_limit' => $handling['date'] ?? $current['handling_limit'] ?? null,
            // Estimated delivery day, for "Entregas de hoje" of the picking display (CON-1814).
            'delivery_date' => self::deliveryDate($remote) ?? ($current['delivery_date'] ?? null),
            'printed_at' => $current['printed_at'] ?? null,
            'printed_by' => $current['printed_by'] ?? null,
            'packed_at' => $current['packed_at'] ?? null,
            'invoice_key' => $current['invoice_key'] ?? null,
            'warehouse' => $current['warehouse'] ?? null,
            // Recipient and destination zip of the label, shown on the scan result (ui-ppc#73).
            'receiver_name' => self::receiverField($remote, 'receiver_name') ?? ($current['receiver_name'] ?? null),
            'zip_code' => self::receiverField($remote, 'zip_code') ?? ($current['zip_code'] ?? null),
            'synced_at' => $remote !== null ? date('Y-m-d H:i:s') : ($current['synced_at'] ?? null),
        ];
        // Last "Reconferir" of the picking display, kept across syncs.
        foreach (['rechecked_at', 'rechecked_by'] as $key) {
            if (!empty($current[$key])) {
                $summary[$key] = $current[$key];
            }
        }
        $releasedAt = self::releasedAt($summary, $current, $remote !== null);
        if ($releasedAt !== null) {
            $summary['released_at'] = $releasedAt;
        }

        return $summary;
    }

    /**
     * When this system first saw the label released (api-platform-integration, 28/12 21:01 case). Mercado Livre
     * flips the substatus to `printed` as soon as ANY client downloads the label, and the label cache does that
     * on the shipment webhook, so the automatic print could miss a label that nobody printed. The mark is set
     * when the shipment is seen `ready_to_print`, or seen printable right after a state that was not (an
     * observed transition); a shipment first seen already `printed` gets none (printed elsewhere, never reprinted).
     */
    private static function releasedAt(array $summary, array $current, bool $answered): ?string
    {
        $kept = $current['released_at'] ?? null;
        if (!empty($kept) || !$answered || !self::isPrintable($summary)) {
            return !empty($kept) ? (string) $kept : null;
        }
        $transition = ($current['status'] ?? '') !== '' && !self::isPrintable($current);
        if ((string) $summary['substatus'] === 'ready_to_print' || $transition) {
            return date('Y-m-d H:i:s');
        }

        return null;
    }

    /** Estimated delivery date of the shipment (shipments API v1 lead_time / shipping_option), null when absent. */
    private static function deliveryDate(?array $remote): ?string
    {
        if ($remote === null) {
            return null;
        }
        $candidates = [
            $remote['lead_time']['estimated_delivery_time']['date'] ?? null,
            $remote['shipping_option']['estimated_delivery_time']['date'] ?? null,
            $remote['lead_time']['estimated_delivery_final']['date'] ?? null,
            $remote['shipping_option']['estimated_delivery_final']['date'] ?? null,
        ];
        foreach ($candidates as $date) {
            if (is_string($date) && trim($date) !== '') {
                return trim($date);
            }
        }

        return null;
    }

    /** A field of the shipment's receiver address (shipments API v1 or the destination of the newer one). */
    private static function receiverField(?array $remote, string $field): ?string
    {
        if ($remote === null) {
            return null;
        }
        $value = $remote['receiver_address'][$field]
            ?? $remote['destination']['shipping_address'][$field]
            ?? ($field === 'receiver_name' ? ($remote['destination']['receiver_name'] ?? null) : null);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value !== '' ? mb_substr($value, 0, 120) : null;
    }

    /** Label shipments the seller hands over (agency, collection, post office) whose limit comes from /shipments/{id}/sla. */
    private const SLA_LOGISTIC_TYPES = ['xd_drop_off', 'cross_docking', 'drop_off'];

    /**
     * Mercado Livre sends no `lead_time.estimated_handling_limit` on agency shipments, so "Despachar até" was empty
     * (api-platform-integration#694). The limit is `expected_date` of GET /shipments/{id}/sla: read it while the
     * shipment is still to be handed over and the summary has no limit yet.
     */
    public static function needsSla(array $summary): bool
    {
        return in_array((string) ($summary['logistic_type'] ?? ''), self::SLA_LOGISTIC_TYPES, true)
            && in_array((string) ($summary['status'] ?? ''), ['pending', 'handling', 'ready_to_ship'], true)
            && empty($summary['handling_limit']);
    }

    /** Summary with `handling_limit` = sla `expected_date` (unchanged when the answer has none). */
    public static function withSla(array $summary, mixed $sla): array
    {
        $date = is_array($sla) && is_string($sla['expected_date'] ?? null) ? trim($sla['expected_date']) : '';
        if ($date !== '' && strtotime($date) !== false) {
            $summary['handling_limit'] = $date;
        }

        return $summary;
    }

    public static function usesLabel(array $summary): bool
    {
        return in_array((string) ($summary['logistic_type'] ?? ''), self::LABEL_LOGISTIC_TYPES, true);
    }

    /** Mercado Livre prints only ready_to_ship shipments that are ready_to_print (first time) or printed (reprint). */
    public static function isPrintable(array $summary): bool
    {
        return self::usesLabel($summary)
            && ($summary['status'] ?? '') === 'ready_to_ship'
            && in_array((string) ($summary['substatus'] ?? ''), ['ready_to_print', 'printed'], true);
    }

    /**
     * Why a scanned label must not be packed: the sale was cancelled, or the parcel already left
     * (shipped, delivered or returned). Null when it can be packed.
     */
    public static function scanBlockReason(array $summary, bool $orderCancelled = false): ?string
    {
        $status = (string) ($summary['status'] ?? '');
        if ($orderCancelled || $status === 'cancelled') {
            return 'cancelled';
        }

        return in_array($status, ['shipped', 'delivered', 'not_delivered'], true) ? 'already_shipped' : null;
    }

    /**
     * Label shipments that are paid but whose label Mercado Livre does not release yet: the sale
     * invoice (NF-e) is missing, or Mercado Livre holds the shipment (buffered) until its date.
     */
    public static function waitingReason(array $summary): ?string
    {
        if (!self::usesLabel($summary)) {
            return null;
        }

        $status = (string) ($summary['status'] ?? '');
        $substatus = (string) ($summary['substatus'] ?? '');
        if ($status === 'ready_to_ship' && $substatus === 'invoice_pending') {
            return 'invoice_pending';
        }

        return $status === 'pending' ? 'buffered' : null;
    }

    /** True when the stored summary is older than $maxAgeSeconds (or was never synced). */
    public static function isStale(array $summary, int $maxAgeSeconds, ?int $now = null): bool
    {
        $syncedAt = strtotime((string) ($summary['synced_at'] ?? ''));

        return $syncedAt === false || (($now ?? time()) - $syncedAt) > $maxAgeSeconds;
    }

    /** Flex labels never carry the DANFE page; agency, collection and post office ones may. */
    public static function isLabelOnlyShipment(array $summary): bool
    {
        return (string) ($summary['logistic_type'] ?? '') === 'self_service';
    }

    /**
     * Whether a cart's shipment is synced with Mercado Livre on a refresh (api-platform-integration#584).
     * Fulfillment is never synced; `$wanted` (order ids as keys) limits the sync to the carts holding one of
     * those orders, null syncs every cart.
     *
     * @param list<int> $orderIds every order of the cart
     * @param array<int, int|string>|null $wanted
     */
    public static function needsSync(array $summary, array $orderIds, ?array $wanted): bool
    {
        if ((string) ($summary['logistic_type'] ?? '') === 'fulfillment') {
            return false;
        }
        if ($wanted === null) {
            return true;
        }
        foreach ($orderIds as $orderId) {
            if (isset($wanted[(int) $orderId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groups label requests. Mercado Livre has no parameter to leave the DANFE out of /shipment_labels,
     * so without the DANFE every shipment that may carry it is requested alone (its label is page 1)
     * and Flex shipments keep being requested together.
     *
     * @param list<array{shipment: array}> $entries
     * @return list<list<array{shipment: array}>>
     */
    public static function labelBatches(array $entries, int $batchSize, bool $labelOnly): array
    {
        if (!$labelOnly) {
            return array_chunk($entries, max(1, $batchSize));
        }

        $flex = array_values(array_filter($entries, static fn (array $entry): bool => self::isLabelOnlyShipment($entry['shipment'])));
        $others = array_values(array_filter($entries, static fn (array $entry): bool => !self::isLabelOnlyShipment($entry['shipment'])));

        return array_merge(
            array_chunk($flex, max(1, $batchSize)),
            array_map(static fn (array $entry): array => [$entry], $others)
        );
    }

    /** First ^XA...^XZ block of a ZPL document (the label, without the DANFE block that follows it). */
    public static function firstZplLabel(string $zpl): string
    {
        return preg_match('/\^XA.*?\^XZ/s', $zpl, $match) ? $match[0] : $zpl;
    }

    /**
     * Logistic modality shown next to the order status (Full, Flex...). Unlike modeLabel it also names Full, which
     * prints no label here; "" when the shipment is unknown.
     */
    public static function logisticLabel(array $summary): string
    {
        return ((string) ($summary['logistic_type'] ?? '')) === 'fulfillment'
            ? 'Full'
            : self::modeLabel($summary);
    }

    /** Warehouse the sale ships from, kept on the summary: ['id' => int, 'name' => string, 'kind' => own|fulfillment]. */
    public static function withWarehouse(array $summary, int $id, string $name, string $kind): array
    {
        $summary['warehouse'] = ['id' => $id, 'name' => trim($name), 'kind' => $kind];

        return $summary;
    }

    public static function modeLabel(array $summary): string
    {
        return self::MODE_LABELS[(string) ($summary['logistic_type'] ?? '')] ?? '';
    }

    /**
     * Reads what a barcode scanner typed from a printed label.
     *  - Flex QR code: JSON carrying the shipment id ({"id":"4884...","t":"lm",...}).
     *  - Agency / collection barcode (Code128): the shipment id digits.
     *  - DANFE simplificado barcode: the 44-digit NF-e access key.
     *
     * @return array{type: 'shipment'|'invoice_key', value: string}|null
     */
    public static function parseScanCode(string $raw): ?array
    {
        $code = trim($raw);
        if ($code === '') {
            return null;
        }

        // Leitores USB em modo teclado (ABNT2/US trocado) e colagens em editores de texto
        // trocam aspas retas por tipográficas ou omitem aspas, chaves e dois-pontos.
        if ($code[0] === '{' || preg_match('/(?<![a-z_])(?:shipment_)?id(?![a-z_])/i', $code)) {
            $normalized = self::normalizeQuotes($code);
            $decoded = json_decode($normalized, true);
            $id = is_array($decoded) ? trim((string) ($decoded['id'] ?? $decoded['shipment_id'] ?? '')) : '';
            if (ctype_digit($id)) {
                return ['type' => 'shipment', 'value' => $id];
            }

            if (preg_match('/(?<![a-z_])(?:shipment_)?id[^0-9a-z]{0,12}(\d{8,14})(?!\d)/i', $normalized, $match)) {
                return ['type' => 'shipment', 'value' => $match[1]];
            }

            return null;
        }

        $digits = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($digits) === 44) {
            return ['type' => 'invoice_key', 'value' => $digits];
        }

        if ($digits !== '' && strlen($digits) >= 8 && strlen($digits) <= 14 && $digits === preg_replace('/\s+/', '', $code)) {
            return ['type' => 'shipment', 'value' => $digits];
        }

        return null;
    }

    private static function normalizeQuotes(string $code): string
    {
        return str_replace(
            ["\u{201C}", "\u{201D}", "\u{201E}", "\u{201F}", "\u{2033}", "\u{2036}", "\u{2018}", "\u{2019}", "\u{201A}", "\u{201B}", "\u{2032}", "\u{2035}", "\u{00AB}", "\u{00BB}", "\u{00B4}", "\u{FF02}", "\u{FF07}", "'", '`'],
            '"',
            $code
        );
    }

    /** "Cor: Preto · Tamanho: M" from the order item's variation_attributes. */
    public static function describeVariation(mixed $attributes): string
    {
        if (!is_array($attributes)) {
            return '';
        }

        $parts = [];
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $name = trim((string) ($attribute['name'] ?? $attribute['id'] ?? ''));
            $value = trim((string) ($attribute['value_name'] ?? $attribute['value_id'] ?? ''));
            if ($value !== '') {
                $parts[] = $name !== '' ? $name . ': ' . $value : $value;
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Substatus of a shipment still `ready_to_ship` whose parcel is already out of the seller's hands: left at the
     * agency / drop-off point, collected by the carrier, or already at a carrier hub or Mercado Livre warehouse.
     */
    private const LEFT_SUBSTATUSES = ['dropped_off', 'picked_up', 'in_hub', 'in_warehouse'];

    /**
     * The parcel already left the bench: shipped, delivered, not delivered, or handed over at the agency/carrier
     * (CON-1814). Cancelled is not "left": it never went anywhere.
     */
    public static function hasLeft(?string $status, ?string $substatus = null): bool
    {
        $status = (string) $status;
        if (in_array($status, ['shipped', 'delivered', 'not_delivered'], true)) {
            return true;
        }

        return $status === 'ready_to_ship' && in_array((string) $substatus, self::LEFT_SUBSTATUSES, true);
    }

    /**
     * Shipment on the "Embalados" list of the packing display: packed (today or on an earlier day) and still on
     * the bench. Once it left (agency, carrier, shipped, delivered) or was cancelled it is off the list (CON-1814).
     */
    public static function onPackedList(bool $packed, ?string $packedAt, ?string $status, string $today, ?string $substatus = null): bool
    {
        return $packed && (string) $status !== 'cancelled' && !self::hasLeft($status, $substatus);
    }

    /**
     * Packed today and already gone (a Flex parcel collected by the driver): off "Embalados" (sent in
     * `left_today`), but its label can still be printed again the same day (CON-1814). Cancelled is never in.
     */
    public static function leftToday(array $shipment, string $today): bool
    {
        return in_array((string) ($shipment['status'] ?? ''), ['shipped', 'delivered', 'not_delivered'], true)
            && str_starts_with((string) ($shipment['packed_at'] ?? ''), $today);
    }
}
