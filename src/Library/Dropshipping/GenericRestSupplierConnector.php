<?php

namespace ControleOnline\Library\Dropshipping;

/**
 * Connector for any supplier with a JSON/REST API, driven only by SupplierConfig::$mapping (api-platform-integration#533):
 *
 *   stock:  {path: "/stock", sku_param: "sku", list: "data.items", sku: "sku", quantity: "stock", cost: "price", lead_time: "days"}
 *   order:  {path: "/orders", fields: {reference, items, sku, quantity, recipient}, id: "data.id", status: "data.status", tracking: "data.tracking"}
 *   status: {path: "/orders/{id}", status: "data.status", tracking: "data.tracking"}
 *
 * Paths read "a.b.c" in the response. Nothing here knows a particular supplier: adapters extend this class only to
 * fix a mapping, or implement SupplierConnector when the API does not fit.
 */
class GenericRestSupplierConnector implements SupplierConnector
{
    public function __construct(
        protected readonly SupplierConfig $config,
        protected readonly SupplierTransport $transport,
    ) {
    }

    public function key(): string
    {
        return $this->config->key;
    }

    public function fetchStock(?array $skus = null): array
    {
        $map = $this->section('stock');
        $path = (string) ($map['path'] ?? '');
        if ($path === '') {
            throw new SupplierException('Mapeamento de estoque ausente (stock.path).');
        }
        $out = [];
        $paramName = (string) ($map['sku_param'] ?? '');
        if ($skus !== null && $paramName !== '') {
            foreach (array_chunk(array_values(array_unique($skus)), max(1, (int) ($map['chunk'] ?? 50))) as $chunk) {
                $url = $this->url($path) . (str_contains($path, '?') ? '&' : '?') . http_build_query([$paramName => implode(',', $chunk)]);
                $out += $this->parseStock($this->call('GET', $url), $map);
            }

            return $out;
        }

        return $this->parseStock($this->call('GET', $this->url($path)), $map);
    }

    public function placeOrder(SupplierOrderRequest $request): SupplierOrderResult
    {
        $map = $this->section('order');
        if (($map['path'] ?? '') === '') {
            throw new SupplierException('Mapeamento de pedido ausente (order.path).');
        }
        $fields = $map['fields'] ?? [];
        $items = array_map(static fn (array $item): array => [
            ($fields['sku'] ?? 'sku') => $item['sku'],
            ($fields['quantity'] ?? 'quantity') => $item['quantity'],
        ], $request->items);
        $payload = [
            ($fields['reference'] ?? 'reference') => $request->reference,
            ($fields['items'] ?? 'items') => $items,
            ($fields['recipient'] ?? 'recipient') => $request->recipient,
        ];
        try {
            $response = $this->call('POST', $this->url((string) $map['path']), $payload);
        } catch (SupplierException $exception) {
            return new SupplierOrderResult(false, null, null, null, $exception->getMessage());
        }

        $id = self::path($response, (string) ($map['id'] ?? 'id'));

        return new SupplierOrderResult(
            $id !== null,
            $id !== null ? (string) $id : null,
            self::stringOrNull(self::path($response, (string) ($map['status'] ?? 'status'))),
            self::stringOrNull(self::path($response, (string) ($map['tracking'] ?? 'tracking'))),
            $id === null ? 'O fornecedor não devolveu o id do pedido.' : null,
        );
    }

    public function orderStatus(string $supplierOrderId): SupplierOrderResult
    {
        $map = $this->section('status');
        if (($map['path'] ?? '') === '') {
            throw new SupplierException('Mapeamento de status ausente (status.path).');
        }
        $response = $this->call('GET', $this->url(str_replace('{id}', rawurlencode($supplierOrderId), (string) $map['path'])));

        return new SupplierOrderResult(
            true,
            $supplierOrderId,
            self::stringOrNull(self::path($response, (string) ($map['status'] ?? 'status'))),
            self::stringOrNull(self::path($response, (string) ($map['tracking'] ?? 'tracking'))),
        );
    }

    /** @param array<mixed>|null $response @param array<string, mixed> $map @return array<string, SupplierStockItem> */
    protected function parseStock(?array $response, array $map): array
    {
        $rows = self::path($response, (string) ($map['list'] ?? ''));
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sku = trim((string) (self::path($row, (string) ($map['sku'] ?? 'sku')) ?? ''));
            $quantity = self::path($row, (string) ($map['quantity'] ?? 'quantity'));
            if ($sku === '' || !is_numeric($quantity)) {
                continue;
            }
            $cost = self::path($row, (string) ($map['cost'] ?? ''));
            $lead = self::path($row, (string) ($map['lead_time'] ?? ''));
            $out[$sku] = new SupplierStockItem(
                $sku,
                max(0.0, (float) $quantity),
                is_numeric($cost) ? (float) $cost : null,
                is_numeric($lead) ? (int) $lead : null,
            );
        }

        return $out;
    }

    /** @return array<string, mixed> */
    protected function section(string $name): array
    {
        $section = $this->config->mapping[$name] ?? [];

        return is_array($section) ? $section : [];
    }

    protected function url(string $path): string
    {
        return $this->config->baseUrl . '/' . ltrim($path, '/');
    }

    /** @param array<string, mixed>|null $json @return array<mixed>|null */
    protected function call(string $method, string $url, ?array $json = null): ?array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->config->token !== '') {
            $headers[$this->config->authHeader] = trim($this->config->authScheme . ' ' . $this->config->token);
        }
        $response = $this->transport->request($method, $url, $headers, $json);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            // The URL and the body can carry tokens or personal data: only the status goes to the message.
            throw new SupplierException(sprintf('Fornecedor %s respondeu HTTP %d.', $this->config->key, $response['status']));
        }

        return $response['body'];
    }

    /** @param array<mixed>|null $data */
    public static function path(?array $data, string $path): mixed
    {
        if ($path === '') {
            return $data;
        }
        $current = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
