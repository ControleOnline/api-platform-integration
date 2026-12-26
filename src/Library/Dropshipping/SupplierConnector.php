<?php

namespace ControleOnline\Library\Dropshipping;

/** What the system needs from a dropshipping supplier; one implementation per supplier API. */
interface SupplierConnector
{
    public function key(): string;

    /**
     * Stock of the given supplier SKUs (null = whole catalogue when the API allows it).
     *
     * @param list<string>|null $skus
     * @return array<string, SupplierStockItem> keyed by supplier SKU
     */
    public function fetchStock(?array $skus = null): array;

    public function placeOrder(SupplierOrderRequest $request): SupplierOrderResult;

    public function orderStatus(string $supplierOrderId): SupplierOrderResult;
}
