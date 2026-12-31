<?php

declare(strict_types=1);

// Drains the queue by hand or by cron (host without the Firebase trigger): php bin/consume.php [provider] [--dry-run]
// Without a provider: the queue of the providers that have no Firebase project of their own.
require __DIR__ . '/../src/bootstrap.php';

$provider = current(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '-'))) ?: '';
$worker = WebhookWorker\build(WebhookWorker\settings());
try {
    if (in_array('--dry-run', $argv, true)) {
        echo 'queued=' . $worker->count($provider) . "\n";
        exit(0);
    }
    $lock = fopen(sys_get_temp_dir() . '/webhook-worker-' . $provider . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        echo "another run is in progress\n";
        exit(0);
    }
    echo http_build_query($worker->drain($provider), '', ' ') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'consume failed: ' . $e->getMessage() . "\n");
    exit(1);
}
