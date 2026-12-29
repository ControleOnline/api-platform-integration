<?php

declare(strict_types=1);

/**
 * Consumption report of the separate webhook worker (api-community#1086), from WORKER_METRICS_LOG.
 * Prints Markdown ready for the issue: rounds, events per hour/day, time/CPU/memory (mean, p95, peak),
 * cost per event and traffic per destination (Firestore, API).
 *
 *   php bin/metrics-report.php [/path/metrics.jsonl] [--since=2026-12-29T00:00:00Z]
 */
$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '--')));
$options = getopt('', ['since:']);
$file = $args[0] ?? (getenv('WORKER_METRICS_LOG') ?: '');
if ($file === '' || !is_readable($file)) {
    fwrite(STDERR, "metrics file not found (argument or WORKER_METRICS_LOG)\n");
    exit(1);
}
$since = isset($options['since']) ? strtotime((string) $options['since']) : false;

$rows = [];
foreach (new SplFileObject($file) as $line) {
    $row = json_decode((string) $line, true);
    if (is_array($row) && isset($row['at']) && ($since === false || strtotime($row['at']) >= $since)) {
        $rows[] = $row;
    }
}
if ($rows === []) {
    echo "Sem rodadas no periodo.\n";
    exit(0);
}

$stat = static function (array $values): array {
    sort($values);
    $n = count($values);

    return $n === 0 ? [0, 0, 0] : [array_sum($values) / $n, $values[(int) min($n - 1, ceil($n * 0.95) - 1)], $values[$n - 1]];
};
$col = static fn (string $k): array => array_map(static fn (array $r): float => (float) ($r[$k] ?? 0), $rows);
$sum = static fn (string $k): int => array_sum(array_map(static fn (array $r): int => (int) ($r['stats'][$k] ?? 0), $rows));

$first = strtotime($rows[0]['at']);
$last = strtotime($rows[count($rows) - 1]['at']);
$hours = max(1 / 60, ($last - $first) / 3600);
$perHour = [];
foreach ($rows as $r) {
    $h = substr($r['at'], 0, 13);
    $perHour[$h] = ($perHour[$h] ?? 0) + (int) ($r['stats']['sent'] ?? 0);
}
$triggers = array_count_values(array_map(static fn (array $r): string => (string) ($r['trigger'] ?? '?'), $rows));
$errors = count(array_filter($rows, static fn (array $r): bool => ($r['error'] ?? null) !== null));
$sent = max(1, $sum('sent'));
$traffic = [];
foreach ($rows as $r) {
    foreach ((array) ($r['traffic'] ?? []) as $dest => $t) {
        foreach (['requests', 'out', 'in', 'ms'] as $k) {
            $traffic[$dest][$k] = ($traffic[$dest][$k] ?? 0) + (int) ($t[$k] ?? 0);
        }
    }
}

printf("## Consumo do worker separado (%s → %s, %.1f h)\n\n", $rows[0]['at'], $rows[count($rows) - 1]['at'], $hours);
printf("- Rodadas: %d (%s), com erro: %d\n", count($rows), implode(', ', array_map(static fn ($k, $v) => "$k=$v", array_keys($triggers), $triggers)), $errors);
printf("- Eventos: enviados=%d processados=%d falhas=%d mortos=%d aguardando back-off=%d\n", $sum('sent'), $sum('done'), $sum('failed'), $sum('dead'), $sum('waiting'));
printf("- Eventos/hora: média %.1f, pico %d; eventos/dia (projetado): %d\n\n", $sum('sent') / $hours, max($perHour), (int) round($sum('sent') / $hours * 24));
echo "| Por rodada | média | p95 | pico |\n|---|---|---|---|\n";
foreach (['wall_ms' => 'Tempo (ms)', 'cpu_user_ms' => 'CPU user (ms)', 'cpu_sys_ms' => 'CPU sys (ms)', 'mem_peak_kb' => 'Memória pico (KB)'] as $k => $label) {
    [$avg, $p95, $max] = $stat($col($k));
    printf("| %s | %.0f | %.0f | %.0f |\n", $label, $avg, $p95, $max);
}
printf("\nPor evento enviado: %.0f ms de parede, %.1f ms de CPU no worker (o processamento real roda na API).\n\n", array_sum($col('wall_ms')) / $sent, (array_sum($col('cpu_user_ms')) + array_sum($col('cpu_sys_ms'))) / $sent);
echo "| Destino | requisições | enviado | recebido | tempo médio/req | por dia (projetado) |\n|---|---|---|---|---|---|\n";
foreach ($traffic as $dest => $t) {
    printf("| %s | %d | %.1f KB | %.1f KB | %.0f ms | %.1f MB |\n", $dest, $t['requests'], $t['out'] / 1024, $t['in'] / 1024, ($t['ms'] ?? 0) / max(1, $t['requests']), ($t['out'] + $t['in']) / 1048576 / $hours * 24);
}
