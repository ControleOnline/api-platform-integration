<?php

namespace ControleOnline\Library\Dropshipping;

/** HTTP seam of the supplier connectors: real (Guzzle) in production, a fake in the tests. */
interface SupplierTransport
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array<mixed>|null}
     */
    public function request(string $method, string $url, array $headers = [], ?array $json = null): array;
}
