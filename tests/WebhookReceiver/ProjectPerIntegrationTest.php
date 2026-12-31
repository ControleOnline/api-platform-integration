<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookReceiver;

use PHPUnit\Framework\TestCase;
use WebhookReceiver\Spool;

require_once __DIR__ . '/../../webhook-receiver/src/bootstrap.php';
require_once __DIR__ . '/../../webhook-worker/src/bootstrap.php';

/** Each integration has its own Firebase project: one that stops never holds nor receives the others' events. */
final class ProjectPerIntegrationTest extends TestCase
{
    private const WORKER = [
        'WEBHOOK_API_URL' => 'https://api', 'WEBHOOK_WORKER_TOKEN' => 'x',
        'FIRESTORE_PROJECT' => 'co-outros', 'FIRESTORE_PROJECT_IFOOD' => 'co-ifood', 'FIRESTORE_PROJECT_ASAAS' => 'co-asaas',
    ];

    private function credentials(string $project): string
    {
        return (string) json_encode(['project_id' => $project, 'client_email' => "w@$project", 'private_key' => 'k']);
    }

    private function projectOf(object $firestore): string
    {
        return (new \ReflectionProperty($firestore, 'project'))->getValue($firestore);
    }

    public function testReceiverWritesInTheProjectOfTheIntegration(): void
    {
        $env = fn (string $n): string => ['FIRESTORE_CREDENTIALS_IFOOD' => $this->credentials('co-ifood'), 'FIRESTORE_CREDENTIALS' => $this->credentials('co-outros')][$n] ?? '';

        self::assertSame('co-ifood', $this->projectOf(\WebhookReceiver\firestore($env, 'ifood')));
        self::assertSame('co-outros', $this->projectOf(\WebhookReceiver\firestore($env, 'github')));
    }

    public function testReceiverNeverFallsBackToAnotherProjectWhenTheCredentialIsBroken(): void
    {
        $env = fn (string $n): string => ['FIRESTORE_CREDENTIALS_IFOOD' => '/does/not/exist.json', 'FIRESTORE_CREDENTIALS' => $this->credentials('co-outros')][$n] ?? '';

        $this->expectExceptionMessage('Firestore not configured for ifood');
        \WebhookReceiver\firestore($env, 'ifood');
    }

    public function testDiskReserveIsDrainedPerIntegration(): void
    {
        $dir = sys_get_temp_dir() . '/spool-' . bin2hex(random_bytes(4));
        $spool = new Spool($dir);
        $spool->put('ifood', 'a', ['n' => 1]);
        $spool->put('asaas', 'b', ['n' => 2]);
        $sent = [];
        $store = static function (string $p, string $id) use (&$sent): void {
            $p === 'asaas' ? throw new \RuntimeException('asaas is down') : $sent[] = "$p/$id";
        };

        self::assertSame(1, $spool->drain($store, 10, 'ifood'));
        self::assertSame(['ifood/a'], $sent);
        self::assertCount(1, glob($dir . '/*.json'), 'the other one waits for its own project');
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    /** @return array{0: \WebhookWorker\Worker, 1: \ArrayObject<int, string>} */
    private function worker(string $down = ''): array
    {
        $calls = new \ArrayObject();
        $http = static function (string $method, string $url, string $body) use ($calls, $down): array {
            if (str_contains($url, 'metadata.google.internal')) {
                return [200, '{"access_token":"t"}'];
            }
            if (str_ends_with($url, '/batch')) {
                return [200, (string) json_encode(['results' => array_map(static fn (array $e): array => ['provider' => $e['provider'], 'id' => $e['id'], 'action' => 'delete'], json_decode($body, true)['events'])])];
            }
            preg_match('#/projects/([^/]+)/#', $url, $m);
            $calls[] = $method . ' ' . $m[1];
            if ($m[1] === $down) {
                return [429, '{}'];
            }
            if (str_ends_with($url, ':runQuery')) {
                return [200, (string) json_encode(count(array_keys((array) $calls, $method . ' ' . $m[1], true)) > 1 ? [] : [['document' => ['name' => "projects/{$m[1]}/databases/d/documents/webhooks/ifood/events/e", 'fields' => []]]])];
            }

            return [200, '{"name":"projects/p/databases/d/documents/webhooks/ifood/events/e","fields":{}}'];
        };

        return [\WebhookWorker\build(static fn (string $n): string => self::WORKER[$n] ?? '', $http), $calls];
    }

    public function testWorkerReadsAndDeletesInTheProjectOfTheIntegration(): void
    {
        [$worker, $calls] = $this->worker();
        $worker->one('ifood', 'e');
        $worker->one('github', 'e');

        self::assertSame(['GET co-ifood', 'DELETE co-ifood', 'GET co-outros', 'DELETE co-outros'], (array) $calls);
    }

    public function testSweepOfOneIntegrationTouchesOnlyItsProject(): void
    {
        [$worker, $calls] = $this->worker();
        self::assertSame(1, $worker->drain('ifood')['deleted']);

        self::assertSame(['POST co-ifood', 'DELETE co-ifood'], (array) $calls);
    }

    public function testStoppedProjectDoesNotHoldTheOthers(): void
    {
        [$worker] = $this->worker('co-ifood');
        try {
            $worker->one('ifood', 'e');
            self::fail('quota of the project is over');
        } catch (\RuntimeException) {
        }

        self::assertSame(1, $worker->one('asaas', 'e')['deleted']);
        self::assertSame(1, $worker->one('github', 'e')['deleted']);
    }

    /** @param list<array{0: int, 1: string}> $answers of POST /execute */
    private function executing(array $answers): array
    {
        $log = new \ArrayObject();
        $http = static function (string $method, string $url, string $body) use ($log, &$answers): array {
            if (str_ends_with($url, '/batch')) {
                return [200, '{"results":[{"provider":"ifood","id":"e","action":"delete","execute":{"domain":"shop.b","rows":[7,8]}}]}'];
            }
            if (str_ends_with($url, '/execute')) {
                $log[] = 'execute ' . $body;

                return array_shift($answers) ?? [200, '{"rows":{}}'];
            }
            $method === 'DELETE' && $log[] = 'delete';

            return [200, '{"access_token":"t","name":"projects/p/databases/d/documents/webhooks/ifood/events/e","fields":{}}'];
        };
        $summary = \WebhookWorker\build(static fn (string $n): string => self::WORKER[$n] ?? '', $http, static function (int $s) use ($log): void {
            $log[] = "wait $s";
        })->one('ifood', 'e');

        return [(array) $log, $summary];
    }

    public function testWorkerDeletesFromFirebaseThenExecutesAndWaitsForTheEnd(): void
    {
        [$log, $summary] = $this->executing([[200, '{"rows":{"7":"done","8":"done"}}']]);

        self::assertSame(['delete', 'execute {"domain":"shop.b","rows":[7,8]}'], $log);
        self::assertSame([1, 2, 0], [$summary['deleted'], $summary['executed'], $summary['unfinished']]);
    }

    public function testWorkerAsksAgainOnlyForWhatIsMissing(): void
    {
        [$log, $summary] = $this->executing([[500, ''], [200, '{"rows":{"7":"done","8":"busy"}}'], [200, '{"rows":{"8":"retry"}}']]);

        self::assertSame(['delete', 'execute {"domain":"shop.b","rows":[7,8]}', 'wait 2', 'execute {"domain":"shop.b","rows":[7,8]}', 'wait 5', 'execute {"domain":"shop.b","rows":[8]}'], $log);
        self::assertSame([1, 1], [$summary['executed'], $summary['unfinished']], 'the API runs the failed one again');
    }

    public function testApiOutDuringTheExecutionLeavesTheRowsToTheReserve(): void
    {
        [$log, $summary] = $this->executing(array_fill(0, 9, [0, '']));

        self::assertSame(2, $summary['unfinished']);
        self::assertSame(['wait 2', 'wait 5', 'wait 10', 'wait 20', 'wait 30'], array_values(array_filter($log, static fn (string $l): bool => str_starts_with($l, 'wait'))));
    }
}
