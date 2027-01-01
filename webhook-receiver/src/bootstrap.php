<?php

declare(strict_types=1);

namespace WebhookReceiver;

require_once __DIR__ . '/Receiver.php';
require_once __DIR__ . '/Firestore.php';
require_once __DIR__ . '/Spool.php';

/**
 * Settings: real environment (Locaweb panel / SetEnv) or a config.php OUTSIDE the docroot that
 * returns an array (path in WEBHOOK_RECEIVER_CONFIG, default ../../config.php of the receiver folder).
 *
 *   FIRESTORE_CREDENTIALS_<PROVIDER>  service account of the provider's own project (path outside docroot or JSON)
 *   FIRESTORE_CREDENTIALS             the same, for the providers without a project of their own
 *   FIRESTORE_DATABASE       optional, "(default)"
 *   WEBHOOK_SECRET_<SLUG>    global HMAC secret, comma separated when there is more than one (IFOOD is required: KEEPALIVE is answered here; GITHUB and CLICKSIGN are required: without them the delivery answers 503): GITHUB, WHATSAPP (Meta app secret, /webhook/whatsapp-cloud only), IFOOD, UBER, CLICKSIGN
 *   WHATSAPP_CLOUD_VERIFY_TOKEN  Meta handshake token, same value as the API (WHATSAPP_VERIFY_TOKEN also accepted)
 *   WEBHOOK_SPOOL_DIR        optional, local fallback directory outside the docroot
 *   WEBHOOK_RECEIVER_ENABLED 1 to receive (flag; anything else answers 503 and nothing is stored)
 */
function settings(): \Closure
{
    static $file = null;
    if ($file === null) {
        $path = getenv('WEBHOOK_RECEIVER_CONFIG') ?: dirname(__DIR__, 2) . '/config.php';
        $file = is_file($path) ? (array) (require $path) : [];
    }

    return static function (string $name) use (&$file): string {
        $value = getenv($name);

        return trim((string) ($value !== false && $value !== '' ? $value : ($file[$name] ?? '')));
    };
}

/** True once per key on this host; when the marker cannot be written it stays true (the id is the same document). */
function firstTime(string $key): bool
{
    $dir = sys_get_temp_dir() . '/controleonline-webhook-receiver';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return true;
    }
    $file = $dir . '/last-' . preg_replace('/-\d+$/', '', $key);
    if ((string) @file_get_contents($file) === $key) {
        return false;
    }
    @file_put_contents($file, $key, LOCK_EX);

    return true;
}

/**
 * Each integration has its own Firebase project: FIRESTORE_CREDENTIALS_<PROVIDER> (IFOOD, FOOD99, ASAAS...) names
 * the service account of the provider and its "project_id" says where to write. A provider without one uses
 * FIRESTORE_CREDENTIALS. A file that is named but cannot be read is an error, never another project: the event
 * goes to the disk reserve.
 */
function firestore(\Closure $env, string $provider): Firestore
{
    $source = $env('FIRESTORE_CREDENTIALS_' . strtoupper($provider)) ?: $env('FIRESTORE_CREDENTIALS');
    if ($source !== '' && !str_starts_with($source, '{')) {
        $source = is_file($source) ? (string) file_get_contents($source) : '';
    }
    $credentials = json_decode($source, true);
    if (!is_array($credentials) || empty($credentials['project_id'])) {
        throw new \RuntimeException('Firestore not configured for ' . $provider);
    }

    return new Firestore($credentials, (string) $credentials['project_id'], $env('FIRESTORE_DATABASE') ?: '(default)', sys_get_temp_dir() . '/controleonline-webhook-receiver');
}

function build(\Closure $env): Receiver
{
    $spool = $env('WEBHOOK_SPOOL_DIR') !== '' ? new Spool($env('WEBHOOK_SPOOL_DIR')) : null;

    return new Receiver(
        static function (string $provider, string $id, array $document) use ($env, $spool): void {
            firestore($env, $provider)->write($provider, $id, $document);
            // This project answers again: send what waited on disk for the same provider.
            try {
                $spool?->drain(static fn (string $p, string $i, array $d) => firestore($env, $p)->write($p, $i, $d), 10, $provider);
            } catch (\Throwable $exception) {
                error_log('[webhook-receiver] spool kept: ' . $exception->getMessage());
            }
        },
        $env,
        $spool !== null ? $spool->put(...) : null,
        firstTime(...),
    );
}
