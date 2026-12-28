<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Service\MercadoLivreService;

/**
 * Pure helpers over the orders of one Mercado Livre shipment (a cart with several orders shares one label).
 * Split out of MercadoLivreShippingService to keep it under the 500-line limit (app-community#2330).
 */
final class MercadoLivreShipmentOrders
{
    /**
     * @param list<Order> $orders
     * @return list<int>
     */
    public static function ids(array $orders): array
    {
        return array_map(static fn (Order $order): int => (int) $order->getId(), $orders);
    }

    /**
     * @param list<Order> $orders
     * @param array<int, int|string> $wanted order ids as keys
     */
    public static function hasAny(array $orders, array $wanted): bool
    {
        foreach ($orders as $order) {
            if (isset($wanted[(int) $order->getId()])) {
                return true;
            }
        }

        return false;
    }

    /** The shared shipment summary with this order's own print and pack marks kept. */
    public static function mergeShipment(Order $order, array $shipment): array
    {
        $own = MercadoLivreService::readOrderShipment($order);
        foreach (['printed_at', 'printed_by', 'packed_at'] as $key) {
            if (!empty($own[$key]) && empty($shipment[$key])) {
                $shipment[$key] = $own[$key];
            }
        }

        return $shipment;
    }
}
