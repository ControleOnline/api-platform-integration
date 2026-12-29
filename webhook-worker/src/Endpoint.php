<?php

declare(strict_types=1);

namespace WebhookWorker;

/**
 * The worker is called like a webhook: POST /run with the header X-Webhook-Trigger-Token.
 *   body {"provider": "...", "id": "..."}  the event the Firebase trigger announced
 *   empty body                             drain the whole queue (scheduler)
 * Anything that must be tried again soon answers 503, so the caller retries.
 */
final class Endpoint
{
    /** @return array{0: int, 1: array<string, mixed>} */
    public static function handle(Worker $worker, \Closure $env, string $method, string $path, string $token, string $body): array
    {
        if ($path === '/health') {
            return [200, ['ok' => true]];
        }
        if ($path !== '/run' || strtoupper($method) !== 'POST') {
            return [404, ['error' => 'not found']];
        }
        $expected = $env('WEBHOOK_TRIGGER_TOKEN');
        if (strlen($expected) < 32 || !hash_equals($expected, $token)) {
            return [401, ['error' => 'refused']];
        }
        $event = json_decode($body, true);
        try {
            $summary = isset($event['provider'], $event['id'])
                ? $worker->one((string) $event['provider'], (string) $event['id'])
                : $worker->drain();
        } catch (\Throwable $exception) {
            error_log('[webhook-worker] ' . $exception->getMessage());

            return [503, ['error' => 'try again']];
        }

        // "kept" = the API could not process it now (handler unavailable or event locked by another batch).
        return [$summary['kept'] > 0 ? 503 : 200, $summary];
    }
}
