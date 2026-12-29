<?php

declare(strict_types=1);

/**
 * Separate webhook worker, one round (api-community#1086). Main path is the Firebase trigger
 * (public/index.php); this cron is the spaced reconciliation and the catch-up after a restart.
 *
 *   php bin/consume.php [--limit=100] [--provider=ifood] [--dry-run]
 */
require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['limit:', 'provider:', 'dry-run']);
$provider = isset($options['provider']) && is_string($options['provider']) && $options['provider'] !== '' ? $options['provider'] : null;
$result = (new WebhookWorkerService\Runner(WebhookWorkerService\settings()))
    ->run('cron', (int) ($options['limit'] ?? 100), $provider, isset($options['dry-run']));

$m = $result['metrics'];
if ($m === null) {
    fwrite($result['code'] === 0 ? STDOUT : STDERR, $result['outcome'] . PHP_EOL);
    exit($result['code']);
}
$s = $m['stats'];
printf(
    "%s lidos=%d aguardando=%d enviados=%d processados=%d falhas=%d mortos=%d pulados=%d adiados=%d dry=%d parada=%s | %d ms, cpu %d+%d ms, mem %d KB%s\n",
    $result['outcome'], $s['read'] ?? 0, $s['waiting'] ?? 0, $s['sent'] ?? 0, $s['done'] ?? 0, $s['failed'] ?? 0, $s['dead'] ?? 0,
    $s['skipped'] ?? 0, $s['deferred'] ?? 0, $s['dry'] ?? 0, $s['stopped'] ?? '-', $m['wall_ms'], $m['cpu_user_ms'], $m['cpu_sys_ms'],
    $m['mem_peak_kb'], $m['error'] !== null ? ' erro: ' . $m['error'] : '',
);
exit($result['code']);
