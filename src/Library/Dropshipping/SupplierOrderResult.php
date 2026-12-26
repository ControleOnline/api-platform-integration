<?php

namespace ControleOnline\Library\Dropshipping;

final class SupplierOrderResult
{
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $supplierOrderId = null,
        public readonly ?string $status = null,
        public readonly ?string $tracking = null,
        public readonly ?string $error = null,
    ) {
    }
}
