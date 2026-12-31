<?php

declare(strict_types=1);

// Cron every minute on the receiver host: php bin/drain-spool.php  (moves spooled events to Firestore)
require __DIR__ . '/../src/bootstrap.php';

$env = WebhookReceiver\settings();
$dir = $env('WEBHOOK_SPOOL_DIR');
if ($dir === '') {
    exit(0);
}
// One provider at a time: a project that does not answer keeps only its own events on disk.
$providers = array_unique(array_map(static fn (string $f): string => explode('__', basename($f))[0], glob($dir . '/*.json') ?: []));
$failed = false;
foreach ($providers as $provider) {
    try {
        $n = (new WebhookReceiver\Spool($dir))->drain(
            static fn (string $p, string $id, array $document) => WebhookReceiver\firestore($env, $p)->write($p, $id, $document),
            200,
            $provider,
        );
        echo "$provider drained=$n\n";
    } catch (Throwable $e) {
        $failed = true;
        fwrite(STDERR, "$provider kept: " . $e->getMessage() . "\n");
    }
}
exit($failed ? 1 : 0);
