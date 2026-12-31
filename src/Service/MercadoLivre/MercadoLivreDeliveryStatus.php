<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the "Entregas de hoje" list of the picking display (CON-1814, api-platform-integration#691): which
 * own shipments (Flex, agency, collection; never Full) are due today and not delivered yet, the Portuguese status
 * shown on each card, and the realtime event sent when a Mercado Livre `shipments` notification changes it.
 */
final class MercadoLivreDeliveryStatus
{
    public const REALTIME_EVENT = 'marketplace.shipment.updated';

    /** Off the list for good: delivered, or cancelled (never went anywhere). */
    private const CLOSED_STATUSES = ['delivered', 'cancelled'];

    /** Substatus of a `shipped` parcel on the last leg (the driver is on the way to the buyer). */
    private const ON_ROUTE = ['out_for_delivery', 'on_route'];
    private const ARRIVING = ['soon_deliver', 'at_the_door'];
    private const FAILED_ATTEMPT = ['receiver_absent', 'not_visited', 'bad_address', 'unvisited_address', 'returning_to_sender', 'delayed'];

    /** [key, label] by "status:substatus", then by "status:" (any substatus). */
    private const LABELS = [
        'ready_to_ship:invoice_pending' => ['invoice_pending', 'Aguardando NF-e'],
        'ready_to_ship:ready_to_print' => ['label_ready', 'Etiqueta liberada'],
        'ready_to_ship:printed' => ['label_printed', 'Etiqueta impressa'],
        'ready_to_ship:ready_for_pickup' => ['waiting_pickup', 'Aguardando coleta'],
        'ready_to_ship:picked_up' => ['picked_up', 'Coletado'],
        'ready_to_ship:authorized_by_carrier' => ['picked_up', 'Coletado'],
        'ready_to_ship:dropped_off' => ['dropped_off', 'Postado na agência'],
        'ready_to_ship:in_hub' => ['in_hub', 'No centro do Mercado Livre'],
        'ready_to_ship:in_warehouse' => ['in_hub', 'No centro do Mercado Livre'],
        'ready_to_ship:in_packing_list' => ['in_hub', 'No centro do Mercado Livre'],
        'ready_to_ship:' => ['ready_to_ship', 'Pronto para envio'],
        'shipped:waiting_for_withdrawal' => ['waiting_withdrawal', 'Aguardando retirada'],
        'shipped:' => ['on_the_way', 'Coletado · a caminho'],
        'pending:' => ['preparing', 'Em preparação'],
        'handling:' => ['preparing', 'Em preparação'],
        'not_delivered:' => ['not_delivered', 'Não entregue'],
        'delivered:' => ['delivered', 'Entregue'],
        'cancelled:' => ['cancelled', 'Cancelado'],
    ];

    /**
     * Status of the card: `key` (stable, for colours) and `label` (pt-BR). A label printed and already packed here
     * reads "Embalado · aguardando coleta"; an unknown status falls back to "Pronto para envio"/the raw value.
     *
     * @return array{key: string, label: string}
     */
    public static function describe(array $summary, bool $packed = false): array
    {
        $status = (string) ($summary['status'] ?? '');
        $substatus = (string) ($summary['substatus'] ?? '');

        if ($status === 'shipped') {
            if (in_array($substatus, self::ON_ROUTE, true)) {
                return ['key' => 'on_route', 'label' => 'Em rota de entrega'];
            }
            if (in_array($substatus, self::ARRIVING, true)) {
                return ['key' => 'arriving', 'label' => 'Chegando ao comprador'];
            }
            if (in_array($substatus, self::FAILED_ATTEMPT, true)) {
                return ['key' => 'failed_attempt', 'label' => 'Tentativa de entrega sem sucesso'];
            }
        }

        if ($packed && $status === 'ready_to_ship' && in_array($substatus, ['printed', 'ready_to_print', 'ready_for_pickup', ''], true)) {
            return ['key' => 'packed', 'label' => 'Embalado · aguardando coleta'];
        }

        $pair = self::LABELS[$status . ':' . $substatus] ?? self::LABELS[$status . ':'] ?? null;
        if ($pair === null) {
            return ['key' => $status !== '' ? $status : 'unknown', 'label' => $status !== '' ? $status : 'Sem status'];
        }

        return ['key' => $pair[0], 'label' => $pair[1]];
    }

    /**
     * Day the parcel should reach the buyer (Y-m-d): the estimated delivery date Mercado Livre sent, else the
     * dispatch limit (Flex goes out and arrives the same day). Null when neither is known.
     */
    public static function deliveryDay(array $summary): ?string
    {
        foreach (['delivery_date', 'handling_limit'] as $field) {
            // Mercado Livre dates carry the seller's offset (-03:00): the calendar day is the date part as sent,
            // never converted to the server time zone (22:00-03:00 would become the next day in UTC).
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', trim((string) ($summary[$field] ?? '')), $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * On "Entregas de hoje": an own shipment (label printed here) that is not delivered nor cancelled and
     *  - already left the bench (collected, at the agency, shipped): it stays until Mercado Livre says delivered;
     *  - still here: only when due today or overdue;
     *  - not delivered (failed): only on its delivery day, so a returned parcel does not linger.
     */
    public static function onList(array $summary, string $today): bool
    {
        if (!MercadoLivreShipmentSummary::usesLabel($summary)) {
            return false;
        }
        $status = (string) ($summary['status'] ?? '');
        if ($status === '' || in_array($status, self::CLOSED_STATUSES, true)) {
            return false;
        }
        $day = self::deliveryDay($summary);
        if ($status === 'not_delivered') {
            return $day === $today;
        }
        if (MercadoLivreShipmentSummary::hasLeft($status, (string) ($summary['substatus'] ?? ''))) {
            return true;
        }

        return $day !== null && $day <= $today;
    }

    /** A notification changed what the card shows (status or substatus). */
    public static function changed(array $before, array $after): bool
    {
        return (string) ($before['status'] ?? '') !== (string) ($after['status'] ?? '')
            || (string) ($before['substatus'] ?? '') !== (string) ($after['substatus'] ?? '');
    }

    /**
     * Realtime event (store `orders`, WebSocket + Firebase) of a shipment whose status changed. It carries the
     * new status, so the display updates the card at once and reloads the summary behind it.
     *
     * @param list<int> $orderIds
     */
    public static function realtimeEvent(int $companyId, array $orderIds, array $summary, bool $packed = false): array
    {
        $status = self::describe($summary, $packed);

        return [
            'store' => 'orders',
            'event' => self::REALTIME_EVENT,
            'company' => $companyId,
            'companyId' => $companyId,
            'order' => $orderIds[0] ?? null,
            'order_ids' => array_values(array_map('intval', $orderIds)),
            'shipment_id' => (string) ($summary['id'] ?? ''),
            'status' => (string) ($summary['status'] ?? ''),
            'substatus' => (string) ($summary['substatus'] ?? ''),
            'delivery_status' => $status['key'],
            'delivery_label' => $status['label'],
            'closed' => in_array((string) ($summary['status'] ?? ''), self::CLOSED_STATUSES, true),
            'sentAt' => date(DATE_ATOM),
        ];
    }
}
