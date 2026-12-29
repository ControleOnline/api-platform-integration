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
 *   FIRESTORE_PROJECT        controleonline-integrations
 *   FIRESTORE_CREDENTIALS    path to the service account JSON (outside docroot) or the JSON text
 *   FIRESTORE_DATABASE       optional, "(default)"
 *   WEBHOOK_SECRET_<SLUG>    optional global HMAC secret: GITHUB, WHATSAPP (Meta app secret, /webhook/whatsapp-cloud only), IFOOD, UBER, CLICKSIGN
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

function build(\Closure $env): Receiver
{
    $source = $env('FIRESTORE_CREDENTIALS');
    if ($source !== '' && !str_starts_with($source, '{')) {
        $source = is_file($source) ? (string) file_get_contents($source) : '';
    }
    $credentials = json_decode($source, true);
    $firestore = is_array($credentials) && $env('FIRESTORE_PROJECT') !== ''
        ? new Firestore($credentials, $env('FIRESTORE_PROJECT'), $env('FIRESTORE_DATABASE') ?: '(default)', sys_get_temp_dir() . '/controleonline-webhook-receiver')
        : null;
    $spool = $env('WEBHOOK_SPOOL_DIR') !== '' ? new Spool($env('WEBHOOK_SPOOL_DIR')) : null;

    return new Receiver(
        static function (string $provider, string $id, array $document) use ($firestore): void {
            if ($firestore === null) {
                throw new \RuntimeException('Firestore not configured');
            }
            $firestore->write($provider, $id, $document);
        },
        $env,
        $spool !== null ? $spool->put(...) : null,
    );
}
