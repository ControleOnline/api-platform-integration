<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * "Full" (fulfillment) is a logistic modality, not a stage: the status only tells the progress of the order and the
 * modality / warehouse travel in the shipment summary (ControleOnline/api-platform-integration#406).
 * Maps a Mercado Livre order (order.status) and its shipment (status, substatus, logistic_type) to the ERP order
 * status, as [real_status, label]. Labels are created per tenant when missing, so each stage of the ML cycle has
 * its own status instead of collapsing into "open" (ControleOnline/api-platform-integration#158).
 */
final class MercadoLivreOrderStatus
{
    public const WAITING_PAYMENT = ['pending', 'waiting payment'];
    // A paid sale is a closed sale (#349): dashboards and reports read real_status "closed" as "sold". The ML stage
    // (paid, ready to ship, shipped, not delivered) stays in the label; flows that follow an order until delivery
    // use IN_PROGRESS_LABELS instead of real_status open/pending.
    public const PAID = ['closed', 'paid'];
    public const READY_TO_SHIP = ['closed', 'ready to ship'];
    public const SHIPPED = ['closed', 'shipped'];
    public const DELIVERED = ['closed', 'delivered'];
    public const NOT_DELIVERED = ['pending', 'not delivered'];

    /** Labels of an ML order still moving (not delivered, cancelled nor returned), including the legacy Full ones. */
    public const IN_PROGRESS_LABELS = ['waiting payment', 'paid', 'ready to ship', 'shipped', 'not delivered', 'full', 'shipped by full'];

    /** Labels of a sold order whose items already left (or leave now) the warehouse. */
    public const SOLD_LABELS = ['paid', 'ready to ship', 'shipped', 'delivered', 'not delivered', 'full', 'shipped by full'];

    /** SQL list of IN_PROGRESS_LABELS, for the reconciliation queries. */
    public static function inProgressSql(): string
    {
        return "'" . implode("', '", self::IN_PROGRESS_LABELS) . "'";
    }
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
            return self::SHIPPED;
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
