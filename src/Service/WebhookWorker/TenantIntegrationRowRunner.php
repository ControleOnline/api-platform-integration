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
 * Runs the rows with the context the Messenger worker (tenant:messenger:consume) gives them: tenant database
 * of the representative domain, APP_DOMAIN, no HTTP request and no logged user. It takes the same lock as
 * IntegrationMessageHandler, so two events of one order are never processed at the same time.
 */
final class TenantIntegrationRowRunner implements IntegrationRowRunner
{
    private const LOCK = 'integration:start';

    private bool $reopenFailed = false;
    private ?float $deadline = null;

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

    /** What does not start before $deadline (microtime) is answered as busy: the event stays in Firebase. */
    public function until(?float $deadline): self
    {
        $clone = clone $this;
        $clone->deadline = $deadline;

        return $clone;
    }

    /** Replay of dead events: a row that ran out of retries gets a new round. */
    public function reopeningFailed(): self
    {
        $clone = clone $this;
        $clone->reopenFailed = true;

        return $clone;
    }

    public function run(Request $request, array $rows, ?string $domain): array
    {
        if ($rows === []) {
            return [200, ''];
        }

        $lock = $this->lockFactory->createLock(self::LOCK);
        while (!$lock->acquire()) {
            if ($this->expired()) {
                return [DispatchOutcome::PROCESSING_BUSY, 'integration queue busy'];
            }
            usleep(200_000);
        }

        $requests = [];
        $token = $this->tokenStorage->getToken();
        $environment = [$_ENV['APP_DOMAIN'] ?? null, $_SERVER['APP_DOMAIN'] ?? null, getenv('APP_DOMAIN')];
        try {
            $tenant = $this->tenantDomain($request, $domain);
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

            $outcomes = [];
            foreach ($rows as $row) {
                $outcomes[] = $this->expired()
                    ? IntegrationService::PROCESS_BUSY
                    : $this->integrationService->processNow($row, $this->reopenFailed);
            }

            return self::outcome($outcomes, $rows);
        } catch (\Throwable $exception) {
            // The state of the rows is unknown: keep the event, the next delivery reads the rows again.
            return [DispatchOutcome::PROCESSING_RETRY, mb_substr($exception->getMessage(), 0, 300)];
        } finally {
            foreach (array_reverse($requests) as $previous) {
                $this->requestStack->push($previous);
            }
            $this->tokenStorage->setToken($token);
            self::restore($environment);
            $lock->release();
        }
    }

    /** @param list<string> $outcomes @param list<int> $rows */
    private static function outcome(array $outcomes, array $rows): array
    {
        $error = 'integration ' . implode(',', $rows) . ': ' . implode(',', $outcomes);

        return match (true) {
            in_array(IntegrationService::PROCESS_BUSY, $outcomes, true) => [DispatchOutcome::PROCESSING_BUSY, $error],
            in_array(IntegrationService::PROCESS_RETRY, $outcomes, true) => [DispatchOutcome::PROCESSING_RETRY, $error],
            in_array(IntegrationService::PROCESS_FAILED, $outcomes, true) => [DispatchOutcome::PROCESSING_FAILED, $error],
            default => [200, ''],
        };
    }

    /** Same representative domain per tenant database as tenant:messenger:consume; null = single tenant API. */
    private function tenantDomain(Request $request, ?string $domain): ?string
    {
        if (!filter_var($_ENV['MULTI_TENANCY'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }
        if ($domain === null) {
            $this->requestStack->push($request);
            try {
                $domain = (string) $this->domainService->getDomain();
            } finally {
                $this->requestStack->pop();
            }
        }
        $server = $this->databaseSwitchService->getServerIdsForDomains([$domain])[$domain] ?? null;
        foreach ($server === null ? [] : $this->databaseSwitchService->getAllTenantDomains() as $tenant) {
            if ((int) ($tenant['server_id'] ?? 0) === $server) {
                return (string) $tenant['app_host'];
            }
        }

        return $domain;
    }

    private function expired(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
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
