<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\IntegrationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Executes the `integration` rows of a webhook as soon as they are stored: the worker asks for it right after the
 * event left Firebase and waits for the end, so nothing depends on a schedule. The context is the one the Messenger
 * worker (tenant:messenger:consume) gives them: tenant database of the representative domain, APP_DOMAIN, no HTTP
 * request and no logged user. It takes the same lock as IntegrationMessageHandler, and each row has its own.
 */
final class TenantRowExecutor
{
    private const LOCK = 'integration:start';

    public function __construct(
        private readonly IntegrationService $integrationService,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly DomainService $domainService,
        private readonly RequestStack $requestStack,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LockFactory $lockFactory,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Domain the handler saw for a rebuilt request: it says in which tenant the rows are. */
    public function domainOf(Request $request): string
    {
        $this->requestStack->push($request);
        try {
            return (string) $this->domainService->getDomain();
        } catch (\Throwable) {
            return $request->getHost();
        } finally {
            $this->requestStack->pop();
        }
    }

    /**
     * @param list<int> $rows
     * @param float $deadline microtime until which it may start; what does not start is "busy"
     * @return array<int, string> row => IntegrationService::EXECUTION_*
     */
    public function execute(string $domain, array $rows, float $deadline): array
    {
        if ($rows === []) {
            return [];
        }
        $lock = $this->lockFactory->createLock(self::LOCK);
        while (!$lock->acquire()) {
            if (microtime(true) >= $deadline) {
                return array_fill_keys($rows, IntegrationService::EXECUTION_BUSY);
            }
            usleep(200_000);
        }

        $requests = [];
        $token = $this->tokenStorage->getToken();
        $environment = [$_ENV['APP_DOMAIN'] ?? null, $_SERVER['APP_DOMAIN'] ?? null, getenv('APP_DOMAIN')];
        try {
            $tenant = $this->tenantDomain($domain);
            while (($current = $this->requestStack->pop()) !== null) {
                $requests[] = $current;
            }
            $this->tokenStorage->setToken(null);
            $this->entityManager->clear();
            if ($tenant !== null) {
                $_ENV['APP_DOMAIN'] = $_SERVER['APP_DOMAIN'] = $tenant;
                putenv('APP_DOMAIN=' . $tenant);
                $this->databaseSwitchService->switchDatabaseByDomain($tenant);
            }

            $states = [];
            foreach ($rows as $row) {
                $states[$row] = microtime(true) >= $deadline
                    ? IntegrationService::EXECUTION_BUSY
                    : $this->integrationService->executeWebhookRow($row);
            }

            return $states;
        } finally {
            foreach (array_reverse($requests) as $previous) {
                $this->requestStack->push($previous);
            }
            $this->tokenStorage->setToken($token);
            self::restore($environment);
            $lock->release();
        }
    }

    /** Same representative domain per tenant database as tenant:messenger:consume; null = single tenant API. */
    private function tenantDomain(string $domain): ?string
    {
        if (!filter_var($_ENV['MULTI_TENANCY'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }
        $server = $this->databaseSwitchService->getServerIdsForDomains([$domain])[$domain] ?? null;
        foreach ($server === null ? [] : $this->databaseSwitchService->getAllTenantDomains() as $tenant) {
            if ((int) ($tenant['server_id'] ?? 0) === $server) {
                return (string) $tenant['app_host'];
            }
        }

        return $domain;
    }

    private static function restore(array $environment): void
    {
        [$env, $server, $process] = $environment;
        if ($env === null) {
            unset($_ENV['APP_DOMAIN']);
        } else {
            $_ENV['APP_DOMAIN'] = $env;
        }
        if ($server === null) {
            unset($_SERVER['APP_DOMAIN']);
        } else {
            $_SERVER['APP_DOMAIN'] = $server;
        }
        putenv($process === false ? 'APP_DOMAIN' : 'APP_DOMAIN=' . $process);
    }
}
