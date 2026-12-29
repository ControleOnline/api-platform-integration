<?php

namespace ControleOnline\Service\Picking;

use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;

/**
 * Pure rules of "Reconferir" on the picking display: who may do it, which shipments can go back to the
 * list and which ledger entries undo what was picked.
 */
final class PickingRecheckRules
{
    /** Device config of the display ("Permitir reconferir"). Allowed unless turned off. */
    public const CONFIG_KEY = 'display-picking-allow-recheck';

    public const NOT_ALLOWED = 'recheck_not_allowed';
    public const NOT_RETURNABLE = 'not_returnable';

    private const EPSILON = 1e-9;

    public static function isAllowed(array $deviceConfigs): bool
    {
        $value = $deviceConfigs[self::CONFIG_KEY] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Why a shipment cannot be checked again: cancelled, already gone, or in a state the picking list does
     * not show (it would vanish instead of going back to "A separar"). Null when it can.
     */
    public static function blockReason(array $shipment, bool $orderCancelled = false): ?string
    {
        $blocked = MercadoLivreShipmentSummary::scanBlockReason($shipment, $orderCancelled);
        if ($blocked !== null) {
            return $blocked;
        }
        $returns = MercadoLivreShipmentSummary::isPrintable($shipment)
            || MercadoLivreShipmentSummary::waitingReason($shipment) === 'invoice_pending';

        return $returns ? null : self::NOT_RETURNABLE;
    }

    /**
     * Negative entries that bring each order item back to zero. The ledger is never deleted from; an item
     * with nothing picked gets no entry, so asking twice changes nothing.
     *
     * @param array<int, float> $picked order_product_id => picked quantity
     * @return array<int, float> order_product_id => negative quantity
     */
    public static function reversals(array $picked): array
    {
        $out = [];
        foreach ($picked as $orderProductId => $quantity) {
            if ((float) $quantity > self::EPSILON) {
                $out[(int) $orderProductId] = -(float) $quantity;
            }
        }

        return $out;
    }
}
