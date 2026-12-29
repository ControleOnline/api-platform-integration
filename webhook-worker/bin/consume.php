<?php

declare(strict_types=1);

// Drains the queue by hand or by cron (host without the Firebase trigger): php bin/consume.php [--dry-run]
require __DIR__ . '/../src/bootstrap.php';

$worker = WebhookWorker\build(WebhookWorker\settings());
try {
    if (in_array('--dry-run', $argv, true)) {
        echo 'queued=' . $worker->count() . "\n";
        exit(0);
    }
    $lock = fopen(sys_get_temp_dir() . '/webhook-worker.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        echo "another run is in progress\n";
        exit(0);
    }
    echo http_build_query($worker->drain(), '', ' ') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'consume failed: ' . $e->getMessage() . "\n");
    exit(1);
}
