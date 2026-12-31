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
        use ControleOnline\Service\WebhookWorker\TenantRowExecutor;
    use Doctrine\ORM\EntityManagerInterface;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\RequestStack;
    use Symfony\Component\Lock\LockFactory;
    use Symfony\Component\Lock\Store\InMemoryStore;
    use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
    use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

    /** Same context as the Messenger worker: tenant database, APP_DOMAIN, no request and no user. */
    final class TenantRowExecutorTest extends TestCase
    {
        private RequestStack $requests;
        private TokenStorage $tokens;
        private LockFactory $locks;
        /** @var list<string> */
        private array $log = [];
        /** @var list<string> */
        private array $outcomes = [];

        protected function setUp(): void
        {
            $_ENV['MULTI_TENANCY'] = '1';
            $_ENV['APP_DOMAIN'] = 'api.host';
            $this->requests = new RequestStack();
            $this->requests->push(Request::create('https://api.host/webhook/internal/v1/batch'));
            $this->tokens = new TokenStorage();
            $this->tokens->setToken($this->createStub(TokenInterface::class));
            $this->locks = new LockFactory(new InMemoryStore());
        }

        protected function tearDown(): void
        {
            unset($_ENV['MULTI_TENANCY'], $_ENV['APP_DOMAIN'], $_SERVER['APP_DOMAIN']);
            putenv('APP_DOMAIN');
        }

        public function testExecutesInTheTenantOfTheEventAndRestoresTheRequest(): void
        {
            self::assertSame([7 => 'done', 8 => 'done'], $this->runner()->execute('shop.b', [7, 8], microtime(true) + 5));

            self::assertSame(['switch admin.b', '7 admin.b request=no user=no', '8 admin.b request=no user=no'], $this->log);
            self::assertSame('api.host', $_ENV['APP_DOMAIN']);
            self::assertSame('api.host', $this->requests->getCurrentRequest()?->getHost());
            self::assertNotNull($this->tokens->getToken());
            self::assertTrue($this->locks->createLock('integration:start')->acquire(), 'lock released');
        }

        public function testDomainIsTheOneTheHandlerSaw(): void
        {
            self::assertSame('shop.b', $this->runner()->domainOf(Request::create('https://shop.b/webhook/ifood')));
            self::assertSame('api.host', $this->requests->getCurrentRequest()?->getHost());
        }

        public function testWaitsForMessengerAndGivesUpAtTheDeadline(): void
        {
            $messenger = $this->locks->createLock('integration:start');
            $messenger->acquire();

            self::assertSame([7 => 'busy'], $this->runner()->execute('shop.b', [7], microtime(true) + 0.3));
            self::assertSame([], $this->log);
        }

        public function testErrorRestoresEverything(): void
        {
            $this->outcomes = ['throw'];
            try {
                $this->runner()->execute('shop.b', [7], microtime(true) + 5);
                self::fail('the worker asks again');
            } catch (\RuntimeException) {
            }
            self::assertSame('api.host', $_ENV['APP_DOMAIN']);
            self::assertTrue($this->locks->createLock('integration:start')->acquire(), 'lock released');
        }

        private function runner(): TenantRowExecutor
        {
            $integrations = $this->createStub(IntegrationService::class);
            $integrations->method('executeWebhookRow')->willReturnCallback(function (int $id): string {
                $this->log[] = sprintf('%d %s request=%s user=%s', $id, $_ENV['APP_DOMAIN'], $this->requests->getCurrentRequest() ? 'yes' : 'no', $this->tokens->getToken() ? 'yes' : 'no');
                $outcome = array_shift($this->outcomes) ?? IntegrationService::EXECUTION_DONE;

                return $outcome === 'throw' ? throw new \RuntimeException('database gone') : $outcome;
            });
            $databases = $this->createStub(DatabaseSwitchService::class);
            $databases->method('getServerIdsForDomains')->willReturnCallback(static fn (array $d): array => array_intersect_key(['shop.a' => 1, 'shop.b' => 2], array_flip($d)));
            $databases->method('getAllTenantDomains')->willReturn([['app_host' => 'admin.a', 'server_id' => 1], ['app_host' => 'admin.b', 'server_id' => 2]]);
            $databases->method('switchDatabaseByDomain')->willReturnCallback(function (string $domain): void {
                $this->log[] = "switch $domain";
            });
            $domains = $this->createStub(DomainService::class);
            $domains->method('getDomain')->willReturnCallback(fn (): string => (string) $this->requests->getCurrentRequest()?->getHost());

            return new TenantRowExecutor($integrations, $databases, $domains, $this->requests, $this->tokens, $this->locks, $this->createStub(EntityManagerInterface::class));
        }
    }
}
