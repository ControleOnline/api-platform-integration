<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre Full (Fulfillment) reading: stock by inventory_id, stock operations, replenishment
 * planning, estimated stock age and storage-cost estimate (api-platform-integration#431, epic #415).
 * Nothing here talks to Mercado Livre.
 *
 * Official docs (developers.mercadolivre.com.br "Envios Fulfillment" and "Planejamento de reposição para Fulfilment"):
 * - GET /inventories/{inventory_id}/stock/fulfillment[?include_attributes=conditions]
 * - GET /stock/fulfillment/operations/search and /stock/fulfillment/operations/{id} (12 months back, 60 days per query)
 * - GET /marketplace/fbm/sellers/{seller_id}/user-products/replenishment and /marketplace/fbm/user-products/{id}/replenishment
 *
 * The documentation has NO endpoint for stock age, storage charges or creating inbound shipments: the age is an
 * ESTIMATE (FIFO over the operations of the last 12 months) and the cost is only computed from rates the caller informs.
 * Stock in Full is never sellable ERP stock (rule of api-platform-products#75): it is reported apart.
 */
final class MercadoLivreFull
{
    public const OPERATION_MAX_DAYS = 60;
    public const OPERATION_MAX_BACK_DAYS = 365;
    public const OPERATION_DEFAULT_DAYS = 15;
    public const URGENCIES = ['URGENT', 'THIS_WEEK', 'NEXT_WEEK', 'IN_TWO_WEEKS', 'NO_URGENCY'];
    public const PRODUCT_TAGS = ['STAR_PRODUCTS'];
    /** Age bands (days in Full) used by the estimate; the last one is "older than the 12 months the operations cover". */
    public const BANDS = [
        '0-30' => [0, 30], '31-60' => [31, 60], '61-90' => [61, 90], '91-180' => [91, 180],
        '181-270' => [181, 270], '271-365' => [271, 365], '366+' => [366, null],
    ];
    public const MAX_RATE = 1000.0;

    public static function validInventoryId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9]{4,20}$/', $id) === 1;
    }

    public static function validUserProductId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^(U|MLAU|MLBU|MLMU|MCOU|MLCU)\d{1,10}$/', $id) === 1;
    }

    public static function validCountry(mixed $country): bool
    {
        return is_string($country) && preg_match('/^[A-Z]{2}$/', $country) === 1;
    }

    public static function validSeller(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[1-9]\d{0,19}$/', $id) === 1;
    }

    /** @param list<string>|string|null $value @return list<string>|null null when a value is outside $allowed */
    public static function enumList(mixed $value, array $allowed): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $out = [];
        foreach (is_array($value) ? $value : explode(',', (string) $value) as $v) {
            $v = strtoupper(trim((string) $v));
            if ($v === '') {
                continue;
            }
            if (!in_array($v, $allowed, true)) {
                return null;
            }
            $out[$v] = $v;
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    public static function rows(?array $body, string $key = 'results'): array
    {
        $rows = $body[$key] ?? null;

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function int(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }

    private static function text(mixed $v): ?string
    {
        return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
    }

    private static function status(mixed $v): ?string
    {
        $s = self::text($v);
        if ($s === null) {
            return null;
        }
        $s = strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', $s));

        return $s === 'damage' ? 'damaged' : $s;
    }

    /** @param array<string, mixed> $row @return list<array<string, mixed>> */
    private static function detail(array $row): array
    {
        $out = [];
        foreach (self::rows($row, 'not_available_detail') as $d) {
            $item = ['status' => self::status($d['status'] ?? null), 'quantity' => self::int($d['quantity'] ?? null) ?? 0];
            $conditions = [];
            foreach (self::rows($d, 'conditions') as $c) {
                $conditions[] = ['condition' => self::text($c['condition'] ?? null), 'quantity' => self::int($c['quantity'] ?? null) ?? 0];
            }
            if ($conditions !== []) {
                $item['conditions'] = $conditions;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Stock of an inventory_id in Full. total = available + not available; the not available units are "fora de venda".
     *
     * @param array<string, mixed> $body @return array<string, mixed>
     */
    public static function normalizeStock(array $body): array
    {
        $available = self::int($body['available_quantity'] ?? null) ?? 0;
        $detail = self::detail($body);
        $notAvailable = self::int($body['not_available_quantity'] ?? null) ?? array_sum(array_column($detail, 'quantity'));
        $references = [];
        foreach (self::rows($body, 'external_references') as $ref) {
            $references[] = array_filter([
                'type' => self::text($ref['type'] ?? null),
                'item_id' => self::text($ref['id'] ?? null),
                'variation_id' => self::text($ref['variation_id'] ?? null),
            ], static fn (mixed $v): bool => $v !== null);
        }

        return [
            'inventory_id' => self::text($body['inventory_id'] ?? null),
            'total' => $available + $notAvailable,
            'available' => $available,
            'not_available' => $notAvailable,
            'not_available_detail' => $detail,
            'references' => $references,
            'sellable_for_erp' => false,
            'note' => 'Estoque do Full não conta como estoque vendável do ERP (api-platform-products#75).',
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizeOperation(array $row): array
    {
        $detail = is_array($row['detail'] ?? null) ? $row['detail'] : [];
        $result = is_array($row['result'] ?? null) ? $row['result'] : [];
        $references = [];
        foreach (self::rows($row, 'external_references') as $ref) {
            $references[] = array_filter(['type' => self::text($ref['type'] ?? null), 'value' => self::text($ref['value'] ?? null)], static fn (mixed $v): bool => $v !== null);
        }

        return [
            'id' => self::text($row['id'] ?? null),
            'inventory_id' => self::text($row['inventory_id'] ?? null),
            'date_created' => self::text($row['date_created'] ?? null),
            'type' => ($t = self::text($row['type'] ?? null)) === null ? null : strtolower($t),
            'available_delta' => self::int($detail['available_quantity'] ?? null) ?? 0,
            'not_available_delta' => self::detail($detail),
            'result' => [
                'total' => self::int($result['total'] ?? null),
                'available' => self::int($result['available_quantity'] ?? null),
                'not_available' => self::int($result['not_available_quantity'] ?? null),
                'not_available_detail' => self::detail($result),
            ],
            'references' => $references,
        ];
    }

    /**
     * Window of the operations search: both dates are sent (default: last 15 days), at most 60 days, not older than 12 months.
     *
     * @return array{ok: true, date_from: string, date_to: string}|array{ok: false, error: string, message: string}
     */
    public static function operationWindow(mixed $from, mixed $to, \DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $zone = $now->getTimezone(); // dates are read in the clock's zone, whatever the process default is
        $parse = static function (mixed $v) use ($zone): ?\DateTimeImmutable {
            if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, $zone);

            return $d !== false && $d->format('Y-m-d') === $v ? $d : null;
        };
        $end = ($to === null || $to === '') ? $today : $parse($to);
        $start = ($from === null || $from === '') ? ($end ?? $today)->modify('-' . self::OPERATION_DEFAULT_DAYS . ' days') : $parse($from);
        if ($start === null || $end === null) {
            return ['ok' => false, 'error' => 'invalid_dates', 'message' => 'date_from/date_to devem ser datas AAAA-MM-DD.'];
        }
        if ($start >= $end || $end > $today) {
            return ['ok' => false, 'error' => 'invalid_dates', 'message' => 'date_from deve ser anterior a date_to e o período não pode estar no futuro.'];
        }
        if ($start < $today->modify('-' . self::OPERATION_MAX_BACK_DAYS . ' days')) {
            return ['ok' => false, 'error' => 'period_too_old', 'message' => 'O Mercado Livre só entrega operações dos últimos 12 meses.'];
        }
        if ($start->diff($end)->days > self::OPERATION_MAX_DAYS) {
            return ['ok' => false, 'error' => 'period_too_long', 'message' => 'O intervalo máximo da consulta de operações é de ' . self::OPERATION_MAX_DAYS . ' dias.'];
        }

        return ['ok' => true, 'date_from' => $start->format('Y-m-d'), 'date_to' => $end->format('Y-m-d')];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizeReplenishment(array $row): array
    {
        $identifiers = is_array($row['identifiers'] ?? null) ? $row['identifiers'] : [];
        $product = is_array($row['product'] ?? null) ? $row['product'] : [];
        $stock = is_array($row['stock'] ?? null) ? $row['stock'] : null;
        $sales = is_array($row['sales'] ?? null) ? $row['sales'] : null;
        $recommendation = is_array($row['recommendation'] ?? null) ? $row['recommendation'] : null;
        $benefits = is_array($row['eligibility_benefits'] ?? null) ? array_values(array_filter(array_map(self::text(...), $row['eligibility_benefits']))) : [];

        $history = [];
        $daysOut = 0;
        foreach (self::rows($sales ?? [], 'sales_history') as $week) {
            $out = self::int($week['days_out_of_stock'] ?? null) ?? 0;
            $daysOut += $out;
            $history[] = [
                'start_date' => self::text($week['start_date'] ?? null),
                'end_date' => self::text($week['end_date'] ?? null),
                'units_sold' => self::int($week['units_sold'] ?? null) ?? 0,
                'days_out_of_stock' => $out,
                'campaigns' => is_array($week['campaigns'] ?? null) ? array_values(array_filter(array_map(self::text(...), $week['campaigns']))) : [],
            ];
        }
        $totals = is_array($sales['sales_totals'] ?? null) ? $sales['sales_totals'] : [];
        $suggested = is_array($recommendation['suggested_quantity'] ?? null) ? $recommendation['suggested_quantity'] : null;

        return [
            'user_product_id' => self::text($identifiers['user_product_id'] ?? null),
            'inventory_id' => self::text($identifiers['inventory_id'] ?? null),
            'seller_sku' => self::text($identifiers['seller_sku'] ?? null),
            'in_full' => self::text($identifiers['inventory_id'] ?? null) !== null,
            'tags' => array_values(array_filter(array_map(self::text(...), is_array($product['tags'] ?? null) ? $product['tags'] : []))),
            'stock' => $stock === null ? null : [
                'total_stock' => self::int($stock['total_stock'] ?? null),
                'shipping_urgency' => self::text($stock['shipping_urgency'] ?? null),
                'minimum_distributable_stock' => self::int($stock['minimum_distributable_stock'] ?? null),
            ],
            'sales' => $sales === null ? null : [
                'period' => self::text($totals['period'] ?? null),
                'currency' => self::text($totals['currency'] ?? null),
                'units_sold' => is_array($totals['units_sold'][0] ?? null) ? self::int($totals['units_sold'][0]['full'] ?? null) : null,
                'gmv' => is_array($totals['gmv'][0] ?? null) && is_numeric($totals['gmv'][0]['full'] ?? null) ? (float) $totals['gmv'][0]['full'] : null,
                'history' => $history,
                'days_out_of_stock' => $daysOut,
            ],
            'recommendation' => $recommendation === null ? null : [
                'type' => self::text($recommendation['recommendation_type'] ?? null),
                'suggested_quantity' => $suggested === null ? null : self::int($suggested['value'] ?? null),
                'suggested_quantity_type' => $suggested === null ? null : self::text($suggested['type'] ?? null),
                'deadline' => self::text($recommendation['replenishment_deadline'] ?? null),
                'frequency' => self::int($recommendation['replenishment_frequency'] ?? null),
            ],
            'eligibility_benefits' => $benefits,
            'aging_benefit_eligible' => in_array('AGING', $benefits, true),
        ];
    }

    /**
     * Units the replenishment planning counts (stock.total_stock: available + awaiting arrival + transfer + fiscal pending)
     * beyond what the Full stock endpoint holds. An ESTIMATE of units pending entry; null when either number is unknown.
     */
    public static function pendingInboundEstimate(?int $planningTotal, ?int $stockTotal): ?int
    {
        return $planningTotal === null || $stockTotal === null ? null : max(0, $planningTotal - $stockTotal);
    }

    /**
     * Estimated age of the units available in Full: FIFO over the operations (positive available delta = a layer
     * received that day, negative = consumed from the oldest). Units not explained by the operations (older than the
     * window) go to the oldest band. This is an estimate, not a Mercado Livre figure.
     *
     * @param list<array<string, mixed>> $operations normalized (any order)
     * @return array<string, mixed>
     */
    public static function estimateAge(array $operations, int $currentAvailable, \DateTimeImmutable $now): array
    {
        usort($operations, static fn (array $a, array $b): int => [(string) $a['date_created'], (string) $a['id']] <=> [(string) $b['date_created'], (string) $b['id']]);
        /** @var list<array{0: \DateTimeImmutable, 1: int}> $layers */
        $layers = [];
        foreach ($operations as $op) {
            $delta = (int) ($op['available_delta'] ?? 0);
            try {
                $when = new \DateTimeImmutable((string) $op['date_created']);
            } catch (\Throwable) {
                continue;
            }
            if ($delta > 0) {
                $layers[] = [$when, $delta];
            } elseif ($delta < 0) {
                $need = -$delta;
                foreach ($layers as $i => [$d, $q]) {
                    if ($need <= 0) {
                        break;
                    }
                    $take = min($q, $need);
                    $layers[$i][1] -= $take;
                    $need -= $take;
                }
                $layers = array_values(array_filter($layers, static fn (array $l): bool => $l[1] > 0));
            }
        }
        $known = array_sum(array_column($layers, 1));
        $reconciled = 0;
        if ($known > $currentAvailable) { // outflows the operations do not explain: the oldest units are gone
            $reconciled = $known - $currentAvailable;
            $drop = $reconciled;
            foreach ($layers as $i => $l) {
                $take = min($l[1], $drop);
                $layers[$i][1] -= $take;
                $drop -= $take;
            }
            $layers = array_values(array_filter($layers, static fn (array $l): bool => $l[1] > 0));
            $known = $currentAvailable;
        }
        $bands = array_fill_keys(array_keys(self::BANDS), 0);
        $oldest = null;
        foreach ($layers as [$when, $qty]) {
            $days = max(0, (int) $when->diff($now)->days);
            $oldest = $oldest === null ? $days : max($oldest, $days);
            $bands[self::bandFor($days)] += $qty;
        }
        $unknown = max(0, $currentAvailable - $known);
        $bands['366+'] += $unknown;

        return [
            'estimated' => true,
            'method' => 'FIFO sobre as operações de estoque do Full dos últimos 12 meses (o Mercado Livre não publica a idade do estoque pela API).',
            'available' => $currentAvailable,
            'bands' => $bands,
            'oldest_known_days' => $oldest,
            'units_older_than_window' => $unknown,
            'units_reconciled' => $reconciled,
        ];
    }

    public static function bandFor(int $days): string
    {
        foreach (self::BANDS as $label => [$min, $max]) {
            if ($days >= $min && ($max === null || $days <= $max)) {
                return $label;
            }
        }

        return '366+';
    }

    /**
     * Rates per unit (R$) per band, informed by the caller: array band => rate, or "91-180=1.5,181-270=2".
     *
     * @return array<string, float>|null null when a band or rate is invalid
     */
    public static function parseRates(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $pairs = [];
        if (is_array($value)) {
            $pairs = $value;
        } else {
            foreach (explode(',', (string) $value) as $part) {
                [$band, $rate] = array_pad(explode('=', trim($part), 2), 2, null);
                if ($band === '' || $rate === null) {
                    return null;
                }
                $pairs[trim($band)] = trim($rate);
            }
        }
        $out = [];
        foreach ($pairs as $band => $rate) {
            if (!isset(self::BANDS[(string) $band]) || !is_numeric($rate) || (float) $rate < 0 || (float) $rate > self::MAX_RATE) {
                return null;
            }
            $out[(string) $band] = (float) $rate;
        }

        return $out;
    }

    /**
     * Storage-cost ESTIMATE: units of each band x the rate the caller informed. The Mercado Livre tariff is not
     * published by API, so without rates there is no cost (null) and nothing is invented.
     *
     * @param array<string, int> $bands @param array<string, float> $rates
     * @return array<string, mixed>
     */
    public static function storageCost(array $bands, array $rates): array
    {
        if ($rates === []) {
            return ['estimated' => true, 'total' => null, 'by_band' => [], 'note' => 'Informe rates (faixa=R$ por unidade) para estimar; a API do Mercado Livre não publica a tarifa de armazenagem.'];
        }
        $by = [];
        $total = 0.0;
        foreach ($rates as $band => $rate) {
            $cost = round(($bands[$band] ?? 0) * $rate, 2);
            $by[$band] = ['units' => $bands[$band] ?? 0, 'rate' => $rate, 'cost' => $cost];
            $total += $cost;
        }

        return ['estimated' => true, 'total' => round($total, 2), 'by_band' => $by, 'note' => 'Estimativa com as tarifas informadas por quem consultou.'];
    }
}
