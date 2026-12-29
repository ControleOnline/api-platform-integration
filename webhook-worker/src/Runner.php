<?php

declare(strict_types=1);

namespace WebhookWorkerService;

use ControleOnline\Service\WebhookWorker\FirestoreWebhookQueue;
use ControleOnline\Service\WebhookWorker\WorkerSignature;
use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

/**
 * Wiring of one worker round, shared by the cron (bin/consume.php) and the Firebase trigger
 * (public/index.php): flag, one round per host at a time (flock), metrics line per round.
 */
final class Runner
{
    /** @param \Closure(string): string $env */
    public function __construct(private readonly \Closure $env)
    {
    }

    /** @return array{code: int, outcome: string, metrics: ?array} code 0 = ok/disabled/busy, 1 = error */
    public function run(string $trigger, int $limit, ?string $provider = null, bool $dryRun = false): array
    {
        $env = $this->env;
        if (!in_array(strtolower($env('WEBHOOKS_CONSUME_ENABLED')), ['1', 'true', 'yes', 'on'], true)) {
            return ['code' => 0, 'outcome' => 'disabled', 'metrics' => null];
        }
        $api = $env('WORKER_API_URL');
        $secret = $env('WEBHOOK_WORKER_API_SECRET');
        if (!in_array(strtolower((string) parse_url($api, PHP_URL_SCHEME)), ['http', 'https'], true) || !WorkerSignature::usableSecret($secret)) {
            return ['code' => 1, 'outcome' => 'misconfigured: WORKER_API_URL and WEBHOOK_WORKER_API_SECRET (>= 32 chars) are required', 'metrics' => null];
        }

        $lock = fopen(($env('WORKER_LOCK_FILE') ?: sys_get_temp_dir() . '/controleonline-webhook-worker.lock'), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['code' => 0, 'outcome' => 'busy', 'metrics' => null];
        }

        $metrics = new Metrics();
        $error = null;
        $stats = [];
        try {
            $queue = new FirestoreWebhookQueue($this->client($metrics, 'firestore', 20), $this->tokenProvider());
            $client = new ApiClient($this->client($metrics, 'api', (int) ($env('WORKER_API_TIMEOUT') ?: 240)), $api, $secret);
            $worker = new Worker($queue, $client->send(...), (int) ($env('WORKER_BATCH_SIZE') ?: 20));
            $stats = $worker->round(max(1, $limit), $provider, $dryRun);
        } catch (\Throwable $exception) {
            $error = mb_substr($exception->getMessage(), 0, 300);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $line = $metrics->finish($trigger, $stats, $error);
        Metrics::append($env('WORKER_METRICS_LOG'), $line);

        return ['code' => $error === null ? 0 : 1, 'outcome' => $error === null ? 'ok' : 'error', 'metrics' => $line];
    }

    private function client(Metrics $metrics, string $label, int $timeout): Client
    {
        $stack = HandlerStack::create();
        $stack->push($metrics->middleware($label));

        return new Client(['handler' => $stack, 'timeout' => $timeout, 'connect_timeout' => 5, 'http_errors' => false]);
    }

    /** Firestore access token cached on disk (0600) so each cron run does not fetch a new one. */
    private function tokenProvider(): \Closure
    {
        $env = $this->env;

        return static function () use ($env): string {
            $cache = $env('WORKER_TOKEN_CACHE') ?: sys_get_temp_dir() . '/controleonline-webhook-worker.token';
            $cached = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
            if (is_array($cached) && (int) ($cached['expires'] ?? 0) > time() + 300 && is_string($cached['token'] ?? null)) {
                return $cached['token'];
            }
            $source = $env('WEBHOOK_FIRESTORE_CREDENTIALS');
            if ($source !== '' && !str_starts_with($source, '{')) {
                $source = is_file($source) && is_readable($source) ? (string) file_get_contents($source) : '';
            }
            $credentials = json_decode($source, true);
            if (!is_array($credentials) || !isset($credentials['client_email'], $credentials['private_key'])) {
                throw new \RuntimeException('WEBHOOK_FIRESTORE_CREDENTIALS is missing or not a service account');
            }
            $token = (new ServiceAccountCredentials('https://www.googleapis.com/auth/datastore', $credentials))->fetchAuthToken();
            if (empty($token['access_token'])) {
                throw new \RuntimeException('Firestore service account did not return an access token');
            }
            $old = umask(0077);
            @file_put_contents($cache, json_encode(['token' => $token['access_token'], 'expires' => time() + (int) ($token['expires_in'] ?? 3600)]), LOCK_EX);
            umask($old);

            return (string) $token['access_token'];
        };
    }
}
