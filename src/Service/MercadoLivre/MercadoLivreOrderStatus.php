<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Maps a Mercado Livre order (order.status) and its shipment (status, substatus, logistic_type) to the ERP order
 * status, as [real_status, label]. Labels are created per tenant when missing, so each stage of the ML cycle has
 * its own status instead of collapsing into "open" (ControleOnline/api-platform-integration#158).
 */
final class MercadoLivreOrderStatus
{
    public const WAITING_PAYMENT = ['pending', 'waiting payment'];
    public const PAID = ['open', 'paid'];
    public const READY_TO_SHIP = ['open', 'ready to ship'];
    public const SHIPPED = ['open', 'shipped'];
    public const FULL = ['open', 'full'];
    public const SHIPPED_BY_FULL = ['open', 'shipped by full'];
    public const DELIVERED = ['closed', 'delivered'];
    public const NOT_DELIVERED = ['open', 'not delivered'];
    public const RETURNED = ['canceled', 'returned'];
    public const CANCELED = ['canceled', 'canceled'];

    /** Label already printed or handed over: the seller has nothing left but to ship it. */
    private const READY_SUBSTATUSES = [
        'printed', 'ready_for_pickup', 'ready_for_dropoff', 'dropped_off', 'picked_up', 'in_hub',
        'in_packing_list', 'in_warehouse', 'ready_to_pack', 'packed', 'on_route_to_pickup', 'authorized_by_carrier',
    ];

    /**
     * @param array{status?: string, substatus?: string, logistic_type?: string} $shipment summary kept on the order
     * @param list<string> $tags order tags
     * @return array{0: string, 1: string}
     */
    public static function resolve(string $orderStatus, array $shipment = [], array $tags = []): array
    {
        $orderStatus = strtolower(trim($orderStatus));
        $status = strtolower(trim((string) ($shipment['status'] ?? '')));
        $substatus = strtolower(trim((string) ($shipment['substatus'] ?? '')));
        $full = strtolower(trim((string) ($shipment['logistic_type'] ?? ''))) === 'fulfillment';

        if (in_array($orderStatus, ['cancelled', 'canceled', 'invalid'], true)) {
            return self::isReturn($substatus) ? self::RETURNED : self::CANCELED;
        }

        if (in_array($orderStatus, ['payment_required', 'payment_in_process', 'pending', 'partially_paid'], true)) {
            return self::WAITING_PAYMENT;
        }

        if ($status === 'delivered') {
            return self::DELIVERED;
        }

        if ($status === 'not_delivered') {
            return self::isReturn($substatus) ? self::RETURNED : self::NOT_DELIVERED;
        }

        if ($status === 'cancelled') {
            return self::CANCELED;
        }

        if ($status === 'shipped') {
            return $full ? self::SHIPPED_BY_FULL : self::SHIPPED;
        }

        if ($full) {
            return self::FULL;
        }

        if ($status === 'ready_to_ship' && in_array($substatus, self::READY_SUBSTATUSES, true)) {
            return self::READY_TO_SHIP;
        }

        if ($status === '' && in_array('delivered', $tags, true)) {
            return self::DELIVERED;
        }

        return self::PAID;
    }

    /** returning_to_sender, returned, returning_to_hub, returned_to_warehouse... */
    private static function isReturn(string $substatus): bool
    {
        return str_contains($substatus, 'return');
    }
}
