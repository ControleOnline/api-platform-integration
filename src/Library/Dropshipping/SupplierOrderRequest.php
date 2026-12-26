<?php

namespace ControleOnline\Library\Dropshipping;

/** Sale to be shipped by the supplier (our order id is the idempotency reference). */
final class SupplierOrderRequest
{
    /**
     * @param list<array{sku: string, quantity: float}> $items
     * @param array<string, mixed> $recipient name, document, address, zip, city, state, phone
     */
    public function __construct(
        public readonly string $reference,
        public readonly array $items,
        public readonly array $recipient = [],
        public readonly ?string $channel = null,
        public readonly ?string $channelOrderId = null,
    ) {
    }
}
