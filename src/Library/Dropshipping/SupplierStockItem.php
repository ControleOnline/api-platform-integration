<?php

namespace ControleOnline\Library\Dropshipping;

/** Stock of one supplier SKU, as the supplier reports it. */
final class SupplierStockItem
{
    public function __construct(
        public readonly string $sku,
        public readonly float $quantity,
        public readonly ?float $cost = null,
        public readonly ?int $leadTimeDays = null,
    ) {
    }
}
