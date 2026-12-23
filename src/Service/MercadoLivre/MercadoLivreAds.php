<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre Product Ads (advertising API, api-platform-integration#430, epic #415):
 * normalization of advertisers, campaigns, ads (ad groups) and metrics, date window and validation of the
 * campaign write (pause/activate, daily budget). Nothing here talks to Mercado Livre.
 *
 * Official docs (developers.mercadolivre.com.br, "Product Ads para Catálogo e User Products"; Product Ads reference
 * for create/modify campaign): metrics are limited to 90 days back; budget is the average daily budget.
 */
final class MercadoLivreAds
{
    public const STATUSES = ['active', 'paused'];
    public const MAX_DAYS_BACK = 90;
    /** Daily budget guard rails: a single change may not exceed 5x the current budget, and never 100,000. */
    public const MAX_BUDGET_FACTOR = 5.0;
    public const MAX_BUDGET = 100000.0;
    public const MIN_BUDGET = 1.0;
    public const DEFAULT_METRICS = ['clicks', 'prints', 'cost', 'cpc', 'ctr', 'acos', 'roas', 'cvr', 'units_quantity', 'total_amount'];
    /** Values the documentation lists for the `metrics` parameter. */
    public const ALLOWED_METRICS = [
        'clicks', 'prints', 'ctr', 'cost', 'cpc', 'acos', 'organic_units_quantity', 'organic_units_amount', 'organic_items_quantity',
        'direct_items_quantity', 'indirect_items_quantity', 'advertising_items_quantity', 'cvr', 'roas', 'sov',
        'direct_units_quantity', 'indirect_units_quantity', 'units_quantity', 'direct_amount', 'indirect_amount', 'total_amount',
        'tacos', 'impression_share', 'top_impression_share', 'lost_impression_share_by_budget', 'lost_impression_share_by_ad_rank', 'acos_benchmark',
    ];

    public static function validId(mixed $id): bool
    {
        return (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,19}$/', $id) === 1);
    }

    /** @return list<string>|null null when a metric is not in the documented list */
    public static function metrics(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return self::DEFAULT_METRICS;
        }
        $list = is_array($value) ? $value : explode(',', (string) $value);
        $out = [];
        foreach ($list as $metric) {
            $metric = strtolower(trim((string) $metric));
            if (!in_array($metric, self::ALLOWED_METRICS, true)) {
                return null;
            }
            $out[$metric] = $metric;
        }

        return array_values($out);
    }

    /**
     * Date window (YYYY-MM-DD, site local): defaults to the last 30 days, never in the future, at most 90 days back.
     *
     * @return array{ok: true, date_from: string, date_to: string}|array{ok: false, error: string, message: string}
     */
    public static function window(mixed $from, mixed $to, \DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $parse = static function (mixed $v): ?\DateTimeImmutable {
            if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

            return $d !== false && $d->format('Y-m-d') === $v ? $d : null;
        };
        $end = ($to === null || $to === '') ? $today : $parse($to);
        $start = ($from === null || $from === '') ? ($end ?? $today)->modify('-29 days') : $parse($from);
        if ($start === null || $end === null) {
            return ['ok' => false, 'error' => 'invalid_dates', 'message' => 'date_from/date_to devem ser datas AAAA-MM-DD.'];
        }
        if ($start > $end || $end > $today) {
            return ['ok' => false, 'error' => 'invalid_dates', 'message' => 'O período deve ter início <= fim e não pode estar no futuro.'];
        }
        if ($start < $today->modify('-' . self::MAX_DAYS_BACK . ' days')) {
            return ['ok' => false, 'error' => 'period_too_old', 'message' => 'O Mercado Livre só entrega métricas dos últimos ' . self::MAX_DAYS_BACK . ' dias.'];
        }

        return ['ok' => true, 'date_from' => $start->format('Y-m-d'), 'date_to' => $end->format('Y-m-d')];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizeAdvertiser(array $row): array
    {
        return array_filter([
            'advertiser_id' => isset($row['advertiser_id']) ? (string) $row['advertiser_id'] : null,
            'site_id' => self::text($row['site_id'] ?? null),
            'advertiser_name' => self::text($row['advertiser_name'] ?? null),
            'account_name' => self::text($row['account_name'] ?? null),
        ], static fn (mixed $v): bool => $v !== null);
    }

    /** @return list<array<string, mixed>> rows of a list answer ({results: [...]}, {advertisers: [...]}, or a plain list) */
    public static function rows(?array $body): array
    {
        if ($body === null) {
            return [];
        }
        $rows = array_is_list($body) ? $body : (is_array($body['results'] ?? null) ? $body['results'] : (is_array($body['advertisers'] ?? null) ? $body['advertisers'] : []));

        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizeCampaign(array $row): array
    {
        $out = [
            'id' => isset($row['id']) ? (string) $row['id'] : null,
            'name' => self::text($row['name'] ?? null),
            'status' => self::text($row['status'] ?? null),
            'strategy' => self::text($row['strategy'] ?? null),
            'channel' => self::text($row['channel'] ?? null),
            'currency_id' => self::text($row['currency_id'] ?? null),
            'advertiser_id' => isset($row['advertiser_id']) ? (string) $row['advertiser_id'] : null,
            'date_created' => self::text($row['date_created'] ?? null),
            'last_updated' => self::text($row['last_updated'] ?? null),
        ];
        foreach (['budget', 'daily_budget', 'roas_target', 'acos_target'] as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) {
                $out[$key] = (float) $row[$key];
            }
        }
        if (is_bool($row['automatic_budget'] ?? null)) {
            $out['automatic_budget'] = $row['automatic_budget'];
        }
        if (is_array($row['metrics'] ?? null)) {
            $out['metrics'] = self::normalizeMetrics($row['metrics']);
        }

        return array_filter($out, static fn (mixed $v): bool => $v !== null);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizeAd(array $row): array
    {
        $out = [
            'ad_group_id' => isset($row['id']) ? (string) $row['id'] : (isset($row['ad_group_id']) ? (string) $row['ad_group_id'] : null),
            'item_id' => self::text($row['item_id'] ?? $row['ad_group_external_id'] ?? null),
            'campaign_id' => isset($row['campaign_id']) ? (string) $row['campaign_id'] : null,
            'ad_group_type' => self::text($row['ad_group_type'] ?? null),
            'title' => self::text($row['title'] ?? null),
            'status' => self::text($row['status'] ?? null),
            'catalog_listing' => is_bool($row['catalog_listing'] ?? null) ? $row['catalog_listing'] : null,
            'permalink' => self::text($row['permalink'] ?? null),
        ];
        if (isset($row['price']) && is_numeric($row['price'])) {
            $out['price'] = (float) $row['price'];
        }
        if (is_array($row['metrics'] ?? null)) {
            $out['metrics'] = self::normalizeMetrics($row['metrics']);
        }

        return array_filter($out, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * Numeric metrics only, with the spend/return summary: spend = cost, roas = total_amount / cost (when the API
     * did not send it) and acos = cost / total_amount * 100.
     *
     * @param array<string, mixed> $metrics
     * @return array<string, int|float>
     */
    public static function normalizeMetrics(array $metrics): array
    {
        $out = [];
        foreach ($metrics as $key => $value) {
            if (is_string($key) && is_numeric($value)) {
                $out[strtolower($key)] = $value + 0;
            }
        }
        $cost = (float) ($out['cost'] ?? 0);
        $amount = (float) ($out['total_amount'] ?? 0);
        if (isset($out['cost'])) {
            $out['spend'] = $out['cost'];
        }
        if (!isset($out['roas']) && $cost > 0 && isset($out['total_amount'])) {
            $out['roas'] = round($amount / $cost, 2);
        }
        if (!isset($out['acos']) && $amount > 0 && isset($out['cost'])) {
            $out['acos'] = round($cost / $amount * 100, 2);
        }

        return $out;
    }

    /**
     * Validates a campaign update (pause/activate and/or daily budget) against the current campaign. Only the
     * fields that really change are sent. A refused or unchanged request sends nothing.
     *
     * @param array<string, mixed> $input status, budget
     * @param array<string, mixed> $current normalized campaign
     * @return array{ok: true, request: array<string, mixed>}|array{ok: false, error: string, message: string}
     */
    public static function validateCampaignUpdate(array $input, array $current): array
    {
        $request = [];
        $status = $input['status'] ?? null;
        $budget = $input['budget'] ?? null;
        if ($status === null && $budget === null) {
            return ['ok' => false, 'error' => 'nothing_to_update', 'message' => 'Informe status (active/paused) e/ou budget (orçamento diário).'];
        }
        if (($current['status'] ?? null) === 'deleted') {
            return ['ok' => false, 'error' => 'campaign_deleted', 'message' => 'A campanha foi excluída e não pode ser alterada.'];
        }
        if ($status !== null) {
            if (!is_string($status) || !in_array(strtolower(trim($status)), self::STATUSES, true)) {
                return ['ok' => false, 'error' => 'invalid_status', 'message' => 'status deve ser active ou paused.'];
            }
            $status = strtolower(trim($status));
            if (($current['status'] ?? null) !== $status) {
                $request['status'] = $status;
            }
        }
        if ($budget !== null) {
            if (!(is_int($budget) || is_float($budget) || (is_string($budget) && is_numeric($budget)))) {
                return ['ok' => false, 'error' => 'invalid_budget', 'message' => 'budget deve ser um número (orçamento diário).'];
            }
            $budget = round((float) $budget, 2);
            if ($budget < self::MIN_BUDGET || $budget > self::MAX_BUDGET) {
                return ['ok' => false, 'error' => 'invalid_budget', 'message' => sprintf('budget deve ficar entre %.0f e %.0f.', self::MIN_BUDGET, self::MAX_BUDGET)];
            }
            $currentBudget = isset($current['budget']) ? (float) $current['budget'] : null;
            if ($currentBudget !== null && $currentBudget > 0 && $budget > $currentBudget * self::MAX_BUDGET_FACTOR) {
                return ['ok' => false, 'error' => 'budget_jump_too_large', 'message' => sprintf('O orçamento não pode subir mais de %.0fx de uma vez (atual %.2f).', self::MAX_BUDGET_FACTOR, $currentBudget)];
            }
            if ($currentBudget === null || abs($currentBudget - $budget) >= 0.005) {
                $request['budget'] = $budget;
            }
        }
        if ($request === []) {
            return ['ok' => false, 'error' => 'no_change', 'message' => 'A campanha já está com esses valores; nada foi enviado.'];
        }

        return ['ok' => true, 'request' => $request];
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
