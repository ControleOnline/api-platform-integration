<?php

declare(strict_types=1);

namespace WebhookWorkerService;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Consumption of one round (api-community#1086: "medir antes de migrar"): wall time, CPU user/system,
 * peak memory, events, and requests/bytes/time per destination (firestore, api). One JSON line per round in
 * WORKER_METRICS_LOG; bin/metrics-report.php turns the file into the report for the issue.
 */
final class Metrics
{
    private float $start;
    private array $rusage;
    /** @var array<string, array{requests: int, out: int, in: int, ms: int}> */
    private array $traffic = [];

    public function __construct()
    {
        $this->start = microtime(true);
        $this->rusage = getrusage() ?: [];
    }

    /** Guzzle middleware counting requests and bytes for $label. */
    public function middleware(string $label): callable
    {
        return function (callable $handler) use ($label): callable {
            return function (RequestInterface $request, array $options) use ($handler, $label) {
                $this->traffic[$label] ??= ['requests' => 0, 'out' => 0, 'in' => 0, 'ms' => 0];
                $started = microtime(true);
                ++$this->traffic[$label]['requests'];
                $this->traffic[$label]['out'] += (int) $request->getBody()->getSize() + strlen($request->getUri()->getPath() . $request->getUri()->getQuery());

                return $handler($request, $options)->then(function (ResponseInterface $response) use ($label, $started): ResponseInterface {
                    $this->traffic[$label]['in'] += (int) ($response->getBody()->getSize() ?? 0);
                    $this->traffic[$label]['ms'] += (int) round((microtime(true) - $started) * 1000);

                    return $response;
                });
            };
        };
    }

    /** @param array<string, mixed> $stats */
    public function finish(string $trigger, array $stats, ?string $error = null): array
    {
        $now = getrusage() ?: [];
        $cpu = static fn (array $r, string $k): float => (float) ($r["ru_{$k}.tv_sec"] ?? 0) + (float) ($r["ru_{$k}.tv_usec"] ?? 0) / 1e6;

        return [
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'trigger' => $trigger,
            'wall_ms' => (int) round((microtime(true) - $this->start) * 1000),
            'cpu_user_ms' => (int) round(($cpu($now, 'utime') - $cpu($this->rusage, 'utime')) * 1000),
            'cpu_sys_ms' => (int) round(($cpu($now, 'stime') - $cpu($this->rusage, 'stime')) * 1000),
            'mem_peak_kb' => intdiv(memory_get_peak_usage(true), 1024),
            'stats' => $stats,
            'traffic' => $this->traffic,
            'error' => $error,
        ];
    }

    public static function append(string $file, array $line): void
    {
        if ($file !== '') {
            @file_put_contents($file, json_encode($line, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
