<?php

namespace ControleOnline\Tests\Support;

use ControleOnline\Service\PriceIntelligence\OrderQuoteStore;

/** Orders of the price intelligence kept in memory, with the same contract of OrderQuoteStore. */
class InMemoryQuoteStore extends OrderQuoteStore
{
    /** @var array<int, array{company: int, app: string, type: string, code: string, at: string, info: array<string, mixed>}> */
    public array $orders = [];

    public function __construct()
    {
    }

    public function find(int $companyId, string $app, string $type, string $code): ?array
    {
        foreach ($this->orders as $id => $order) {
            if ([$order['company'], $order['app'], $order['type'], $order['code']] === [$companyId, $app, $type, $code]) {
                return ['id' => $id, 'info' => $order['info']];
            }
        }

        return null;
    }

    public function all(int $companyId, string $type, string $app): array
    {
        $found = [];
        foreach ($this->orders as $id => $order) {
            if ([$order['company'], $order['app'], $order['type']] === [$companyId, $app, $type]) {
                $found[] = ['id' => $id, 'app' => $app, 'info' => $order['info']];
            }
        }

        return $found;
    }

    public function lastUpdate(int $companyId, string $app, string $type): ?string
    {
        $dates = [];
        foreach ($this->orders as $order) {
            if ([$order['company'], $order['app'], $order['type']] === [$companyId, $app, $type]) {
                $dates[] = $order['at'];
            }
        }

        return $dates === [] ? null : max($dates);
    }

    public function save(int $companyId, string $app, string $type, string $code, string $key, array $data, \DateTimeInterface $now): int
    {
        $id = $this->find($companyId, $app, $type, $code)['id'] ?? count($this->orders) + 1;
        $info = $this->orders[$id]['info'] ?? [];
        // Same round trip as the JSON column.
        $info[$key] = json_decode(json_encode($data, JSON_PRESERVE_ZERO_FRACTION), true);
        $this->orders[$id] = ['company' => $companyId, 'app' => $app, 'type' => $type, 'code' => $code, 'at' => $now->format('Y-m-d H:i:s'), 'info' => $info];

        return $id;
    }

    /** @return array<string, mixed> */
    public function info(string $code): array
    {
        foreach ($this->orders as $order) {
            if ($order['code'] === $code) {
                return $order['info'];
            }
        }

        return [];
    }
}
