<?php

declare(strict_types=1);

namespace WebhookWorker;

require_once __DIR__ . '/Firestore.php';
require_once __DIR__ . '/Queues.php';
require_once __DIR__ . '/Worker.php';
require_once __DIR__ . '/Endpoint.php';

/**
 * Settings: environment (Cloud Run) or a config.php outside the docroot returning an array
 * (path in WEBHOOK_WORKER_CONFIG, default: config.php beside the webhook-worker folder).
 * No database variable exists here on purpose: the worker only talks to Firestore and to the API.
 *
 *   WEBHOOK_API_URL                https://api.controleonline.com
 *   WEBHOOK_WORKER_TOKEN           secret of the API batch endpoint (32+ characters)
 *   WEBHOOK_TRIGGER_TOKEN          secret the Firebase trigger / scheduler sends to POST /run (32+ characters)
 *   WEBHOOK_API_AUDIENCE           only on Google: sends the identity of the service account (API: WEBHOOK_WORKER_AUDIENCE)
 *   FIRESTORE_PROJECT              project of the providers without one of their own
 *   FIRESTORE_PROJECT_<PROVIDER>, FIRESTORE_CREDENTIALS_<PROVIDER>  project of one integration (IFOOD, FOOD99, ASAAS)
 *   FIRESTORE_DATABASE             optional, "(default)"
 *   FIRESTORE_CREDENTIALS          service account JSON (text or path); empty on Cloud Run (metadata server)
 */
function settings(): \Closure
{
    static $file = null;
    if ($file === null) {
        $path = getenv('WEBHOOK_WORKER_CONFIG') ?: dirname(__DIR__, 2) . '/config.php';
        $file = is_file($path) ? (array) (require $path) : [];
    }

    return static function (string $name) use (&$file): string {
        $value = getenv($name);

        return trim((string) ($value !== false && $value !== '' ? $value : ($file[$name] ?? '')));
    };
}

/** @return \Closure(string, string, string, array, int): array{0: int, 1: string} status 0 = unreachable */
function http(): \Closure
{
    return static function (string $method, string $url, string $body, array $headers, int $timeout): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ] + ($body !== '' ? [CURLOPT_POSTFIELDS => $body] : []));
        $response = curl_exec($ch);
        $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return [$status, (string) $response];
    };
}

function build(\Closure $env, ?\Closure $http = null, ?\Closure $sleep = null): Worker
{
    $http ??= http();

    return new Worker(new Queues($env, $http), $env, $http, $sleep);
}
