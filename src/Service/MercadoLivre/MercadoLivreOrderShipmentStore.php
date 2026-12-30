<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ExtraDataService;

/**
 * Mercado Livre shipment summary and sold variations kept on the order (api-platform-integration#147).
 * The conference display lists the day's labels from it and resolves a scanned label back to its order.
 * Split out of MercadoLivreService so the legacy file does not grow; MercadoLivreService builds it and
 * exposes it through shipments().
 */
final class MercadoLivreOrderShipmentStore
{
    private const APP_CONTEXT = 'MercadoLivre';

    /**
     * @param \Closure(People): string $sellerIdResolver Mercado Livre user id of the provider ('' when unknown).
     */
    public function __construct(
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly ExtraDataService $extraDataService,
        private readonly \Closure $sellerIdResolver,
    ) {
    }

    public static function read(Order $order): array
    {
        $info = $order->getOtherInformations(true);
        $key = MercadoLivreShipmentSummary::ORDER_KEY;
        $value = is_object($info) && isset($info->$key) ? $info->$key : null;

        return (is_array($value) || is_object($value)) ? (json_decode(json_encode($value), true) ?: []) : [];
    }

    /** Refreshes the shipment from Mercado Livre and stores it on the order, keeping the local print mark. */
    public function sync(Order $order, string $shipmentId, People $provider): ?array
    {
        $shipmentId = trim($shipmentId);
        if ($shipmentId === '') {
            return null;
        }

        $summary = $this->fetchSummary($order, $shipmentId, $provider);
        $this->store($order, $summary);

        return $summary;
    }

    /** Shipment summary from Mercado Livre, with its extra data stored, without writing it on the order. */
    public function fetchSummary(Order $order, string $shipmentId, People $provider): array
    {
        $remote = $this->mercadoLivreClient->getShipment($shipmentId, $provider);
        $summary = MercadoLivreShipmentSummary::fromRemote($shipmentId, is_array($remote) ? $remote : null, self::read($order));
        if (is_array($remote) && MercadoLivreShipmentSummary::needsSla($summary)) {
            $summary = MercadoLivreShipmentSummary::withSla(
                $summary,
                $this->mercadoLivreClient->requestApi('GET', '/shipments/' . rawurlencode($shipmentId) . '/sla', [], $provider)
            );
        }

        if (empty($summary['invoice_key']) && MercadoLivreShipmentSummary::isPrintable($summary)) {
            $summary['invoice_key'] = $this->fetchInvoiceKey($shipmentId, $provider);
        }

        $this->upsert('Order', (int) $order->getId(), 'shipment_id', $shipmentId);
        if (!empty($summary['invoice_key'])) {
            $this->upsert('Order', (int) $order->getId(), 'invoice_key', (string) $summary['invoice_key']);
        }

        return $summary;
    }

    public function store(Order $order, array $summary): void
    {
        $order->addOtherInformations(MercadoLivreShipmentSummary::ORDER_KEY, $summary);
    }

    public function findOrderByShipmentId(string $shipmentId): ?Order
    {
        return $this->findOrder('shipment_id', $shipmentId);
    }

    public function findOrderByInvoiceKey(string $invoiceKey): ?Order
    {
        return $this->findOrder('invoice_key', $invoiceKey);
    }

    /**
     * Sold variation (color, size...) of each order item, kept in the extra data ("particulars") of the
     * order product so the conference display can show what to pack.
     *
     * @param list<array{order_product: OrderProduct, variation_id: string, variation: string}> $variations
     */
    public function storeVariations(array $variations): void
    {
        foreach ($variations as $variation) {
            $orderProductId = (int) $variation['order_product']->getId();
            if ($orderProductId <= 0) {
                continue;
            }
            if ($variation['variation_id'] !== '') {
                $this->upsert('OrderProduct', $orderProductId, 'variation_id', $variation['variation_id']);
            }
            if ($variation['variation'] !== '') {
                $this->upsert('OrderProduct', $orderProductId, 'variation', $variation['variation']);
            }
        }
    }

    public function getVariation(OrderProduct $orderProduct): string
    {
        return (string) ($this->extraDataService->getExtraDataValue(self::APP_CONTEXT, 'OrderProduct', (int) $orderProduct->getId(), 'variation') ?? '');
    }

    /** Mercado Livre variation id of the order item ('' for listings without variations). */
    public function getVariationId(OrderProduct $orderProduct): string
    {
        return (string) ($this->extraDataService->getExtraDataValue(self::APP_CONTEXT, 'OrderProduct', (int) $orderProduct->getId(), 'variation_id') ?? '');
    }

    /** NF-e access key of the sale invoice the Mercado Livre invoicer issued for the shipment, when there is one. */
    private function fetchInvoiceKey(string $shipmentId, People $provider): ?string
    {
        $userId = ($this->sellerIdResolver)($provider);
        if ($userId === '') {
            return null;
        }

        $invoice = $this->mercadoLivreClient->requestApi(
            'GET',
            '/users/' . rawurlencode($userId) . '/invoices/shipments/' . rawurlencode($shipmentId),
            [],
            $provider
        );
        $key = preg_replace('/\D+/', '', (string) ($invoice['attributes']['invoice_key'] ?? '')) ?? '';

        return strlen($key) === 44 ? $key : null;
    }

    private function findOrder(string $field, string $value): ?Order
    {
        $order = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, $field, trim($value), Order::class);

        return $order instanceof Order ? $order : null;
    }

    private function upsert(string $entityName, int $entityId, string $field, string $value): void
    {
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, $entityName, $entityId, $field, $value, 'text', 'mercadolivre');
    }
}
