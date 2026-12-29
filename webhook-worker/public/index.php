<?php

declare(strict_types=1);

/**
 * HTTP entry of the separate webhook worker (api-community#1086, Luiz 29/12 00:35): the Firebase
 * trigger (firebase-trigger/, function on document created in webhooks/{provider}/events) calls
 * POST /run signed with WORKER_TRIGGER_SECRET, like another webhook. The worker runs one round and
 * answers; no resident PHP process listening, no per-minute polling as the main path.
 *
 *   POST /run      X-Worker-Timestamp + X-Worker-Signature (WorkerSignature), body {"provider"?: "..."}
 *   GET  /health   200 {"ok": true}  (no secrets, no queue content)
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use ControleOnline\Service\WebhookWorker\WorkerSignature;

$env = WebhookWorkerService\settings();
header('Cache-Control: no-store');
header('Content-Type: application/json');

$path = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$reply = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if ($path === '/health' && $method === 'GET') {
    $reply(200, ['ok' => true]);
}
if ($path !== '/run' || $method !== 'POST') {
    $reply(404, ['error' => 'not found']);
}
$secret = $env('WORKER_TRIGGER_SECRET');
if (!WorkerSignature::usableSecret($secret)) {
    $reply(404, ['error' => 'not found']);
}
$body = (string) file_get_contents('php://input');
if (!WorkerSignature::verify($secret, (string) ($_SERVER['HTTP_X_WORKER_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_WORKER_SIGNATURE'] ?? ''), $body)) {
    $reply(401, ['error' => 'invalid signature']);
}

$input = json_decode($body, true);
$provider = is_array($input) && is_string($input['provider'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $input['provider']) === 1 ? $input['provider'] : null;
ignore_user_abort(true);
set_time_limit(300);
$result = (new WebhookWorkerService\Runner($env))->run('trigger', 100, $provider);
$s = $result['metrics']['stats'] ?? [];
// "busy" = a round is already running and will read this event too (or the next trigger/cron will).
$reply($result['code'] === 0 ? 200 : 500, [
    'outcome' => $result['outcome'] === 'error' ? 'error' : $result['outcome'],
    'done' => $s['done'] ?? 0, 'failed' => $s['failed'] ?? 0, 'deferred' => $s['deferred'] ?? 0,
    'wall_ms' => $result['metrics']['wall_ms'] ?? 0,
]);
