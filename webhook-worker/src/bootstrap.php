<?php

declare(strict_types=1);

namespace WebhookWorkerService;

/**
 * Settings: real environment or a config.php OUTSIDE the docroot returning an array (path in
 * WEBHOOK_WORKER_CONFIG, default webhook-worker/config.php, mode 0600). Values are also exported
 * with putenv() because the shared classes (FirestoreWebhookQueue) read the environment.
 *
 *   WEBHOOKS_CONSUME_ENABLED       1 to run (flag)
 *   WORKER_API_URL                 https://api.controleonline.com
 *   WEBHOOK_WORKER_API_SECRET      same value as in the API (>= 32 chars)
 *   WORKER_TRIGGER_SECRET          secret of the Firebase trigger -> POST /run (>= 32 chars)
 *   WEBHOOK_FIRESTORE_PROJECT      controleonline-integrations
 *   WEBHOOK_FIRESTORE_CREDENTIALS  path to the webhook-worker service account JSON (outside docroot)
 *   WEBHOOK_FIRESTORE_DATABASE     optional, "(default)"
 *   WORKER_BATCH_SIZE              events per API call (20, max 50)
 *   WORKER_API_TIMEOUT             seconds per API call (240)
 *   WORKER_METRICS_LOG             JSON lines file with the consumption of each round
 *   WORKER_LOCK_FILE / WORKER_TOKEN_CACHE  optional paths (default: system temp dir)
 */
function settings(): \Closure
{
    static $env = null;
    if ($env !== null) {
        return $env;
    }
    $path = getenv('WEBHOOK_WORKER_CONFIG') ?: dirname(__DIR__) . '/config.php';
    $file = is_file($path) ? (array) (require $path) : [];
    foreach ($file as $name => $value) {
        if (is_string($name) && is_scalar($value) && (getenv($name) === false || getenv($name) === '')) {
            putenv($name . '=' . $value);
        }
    }

    return $env = static function (string $name): string {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    };
}
