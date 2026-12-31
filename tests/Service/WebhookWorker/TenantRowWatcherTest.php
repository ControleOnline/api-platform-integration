<?php

declare(strict_types=1);

// Contracts of api-platform-multi-tenancy and api-platform-common used by the runner, when they are not installed.
namespace ControleOnline\Service {
    if (!class_exists(DatabaseSwitchService::class) || !method_exists(DatabaseSwitchService::class, 'getServerIdsForDomains')) {
        if (!class_exists(DatabaseSwitchService::class, false)) {
            class DatabaseSwitchService
            {
                public function switchDatabaseByDomain($domain)
                {
                }

                public function getServerIdsForDomains(array $domains): array
                {
                    return [];
                }

                public function getAllTenantDomains(): array
                {
                    return [];
                }
            }
        }
    }
    if (!class_exists(DomainService::class)) {
        class DomainService
        {
            public function getDomain()
            {
            }
        }
    }
}

namespace ControleOnline\Integration\Tests\Service\WebhookWorker {
    use ControleOnline\Service\DatabaseSwitchService;
    use ControleOnline\Service\DomainService;
    use ControleOnline\Service\IntegrationService;
    use ControleOnline\Service\WebhookWorker\TenantRowWatcher;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\RequestStack;

    /** The worker waits for Messenger to finish the rows; nothing is executed over HTTP. */
    final class TenantRowWatcherTest extends TestCase
    {
        private RequestStack $requests;
        /** @var list<string> */
        private array $log = [];
        /** @var array<int, list<string>> row => next states */
        private array $states = [];
        private bool $broken = false;

        protected function setUp(): void
        {
            $_ENV['MULTI_TENANCY'] = '1';
            $this->requests = new RequestStack();
            $this->requests->push(Request::create('https://api.host/webhook/internal/v1/execute'));
        }

        protected function tearDown(): void
        {
            unset($_ENV['MULTI_TENANCY']);
        }

        public function testWaitsInTheTenantUntilEveryRowIsFinished(): void
        {
            $this->states = [7 => ['busy', 'busy', 'done'], 8 => ['failed']];

            self::assertSame([7 => 'done', 8 => 'failed'], $this->watcher()->wait('shop.b', [7, 8], microtime(true) + 5, 0.01));
            self::assertSame(['switch shop.b', 'row 7', 'row 8', 'row 7', 'row 7'], $this->log);
        }

        public function testAnswersBusyWhenTheTimeIsOver(): void
        {
            $this->states = [7 => array_fill(0, 1000, 'busy')];

            self::assertSame([7 => 'busy'], $this->watcher()->wait('shop.b', [7], microtime(true) + 0.05, 0.01));
        }

        public function testDomainIsTheOneTheHandlerSaw(): void
        {
            self::assertSame('shop.b', $this->watcher()->domainOf(Request::create('https://shop.b/webhook/ifood')));
            self::assertSame('api.host', $this->requests->getCurrentRequest()?->getHost());
        }

        public function testReportsStoppedRowsPerTenantAndDatabasesWithoutAnswer(): void
        {
            self::assertSame(['admin.b' => 4], $this->watcher()->stopped(15, [2 => [[1, 9]]]));
            $this->broken = true;
            self::assertSame(['admin.a' => -1, 'admin.b' => 4], $this->watcher()->stopped(15, [2 => [[1, 9]]]));
        }

        private function watcher(): TenantRowWatcher
        {
            $current = '';
            $integrations = $this->createStub(IntegrationService::class);
            $integrations->method('webhookRowState')->willReturnCallback(function (int $id): string {
                $this->log[] = "row $id";

                return array_shift($this->states[$id]) ?? 'done';
            });
            $integrations->method('countStoppedWebhookRows')->willReturnCallback(static function (int $minutes, array $ignore) use (&$current): int {
                return $current === 'admin.b' && $ignore === [[1, 9]] && $minutes === 15 ? 4 : 0;
            });
            $databases = $this->createStub(DatabaseSwitchService::class);
            $databases->method('getAllTenantDomains')->willReturn([['app_host' => 'admin.a', 'server_id' => 1], ['app_host' => 'admin.b', 'server_id' => 2]]);
            $databases->method('switchDatabaseByDomain')->willReturnCallback(function (string $domain) use (&$current): void {
                $this->log[] = "switch $domain";
                if ($this->broken && $domain === 'admin.a') {
                    throw new \RuntimeException('no answer');
                }
                $current = $domain;
            });
            $domains = $this->createStub(DomainService::class);
            $domains->method('getDomain')->willReturnCallback(fn (): string => (string) $this->requests->getCurrentRequest()?->getHost());

            return new TenantRowWatcher($integrations, $databases, $domains, $this->requests);
        }
    }
}
