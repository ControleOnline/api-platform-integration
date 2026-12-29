<?php

declare(strict_types=1);

// Cron every minute on the receiver host: php bin/drain-spool.php  (moves spooled events to Firestore)
require __DIR__ . '/../src/bootstrap.php';

$env = WebhookReceiver\settings();
$dir = $env('WEBHOOK_SPOOL_DIR');
if ($dir === '') {
    exit(0);
}
$source = $env('FIRESTORE_CREDENTIALS');
if ($source !== '' && !str_starts_with($source, '{')) {
    $source = is_file($source) ? (string) file_get_contents($source) : '';
}
$credentials = json_decode($source, true);
if (!is_array($credentials)) {
    fwrite(STDERR, "Firestore credentials missing\n");
    exit(1);
}
$firestore = new WebhookReceiver\Firestore($credentials, $env('FIRESTORE_PROJECT'), $env('FIRESTORE_DATABASE') ?: '(default)', sys_get_temp_dir() . '/controleonline-webhook-receiver');
try {
    $n = (new WebhookReceiver\Spool($dir))->drain($firestore->write(...));
    echo "drained=$n\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'drain failed: ' . $e->getMessage() . "\n");
    exit(1);
}
