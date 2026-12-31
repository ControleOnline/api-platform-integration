<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\IntegrationService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Follows the `integration` rows of a webhook until Messenger finishes them, in the database of their tenant. The
 * worker waits for this before it stops. Nothing is executed here (IntegrationService::webhookRowState).
 */
final class TenantRowWatcher
{
    public function __construct(
        private readonly IntegrationService $integrationService,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly DomainService $domainService,
        private readonly RequestStack $requestStack,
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
     * @param float $deadline microtime
     * @return array<int, string> row => IntegrationService::EXECUTION_*; "busy" = not finished in time
     */
    public function wait(string $domain, array $rows, float $deadline, float $interval = 0.3): array
    {
        $this->switchTo($domain);
        $states = [];
        while (true) {
            foreach ($rows as $row) {
                if (($states[$row] ?? IntegrationService::EXECUTION_BUSY) === IntegrationService::EXECUTION_BUSY) {
                    $states[$row] = $this->integrationService->webhookRowState($row);
                }
            }
            if (!in_array(IntegrationService::EXECUTION_BUSY, $states, true) || microtime(true) >= $deadline) {
                return $states;
            }
            usleep((int) ($interval * 1_000_000));
        }
    }

    /**
     * @param array<int, list<array{0: int, 1: int}>> $ignore server id => ranges of row ids already known
     * @return array<string, int> tenant domain => stopped rows (only the tenants that have some)
     */
    public function stopped(int $minutes, array $ignore = []): array
    {
        $stopped = [];
        foreach ($this->databaseSwitchService->getAllTenantDomains() as $tenant) {
            $domain = (string) $tenant['app_host'];
            try {
                $this->switchTo($domain);
                $count = $this->integrationService->countStoppedWebhookRows($minutes, $ignore[(int) ($tenant['server_id'] ?? 0)] ?? []);
            } catch (\Throwable) {
                // A tenant whose database does not answer is reported too.
                $count = -1;
            }
            if ($count !== 0) {
                $stopped[$domain] = $count;
            }
        }

        return $stopped;
    }

    private function switchTo(string $domain): void
    {
        if (filter_var($_ENV['MULTI_TENANCY'] ?? false, FILTER_VALIDATE_BOOL)) {
            $this->databaseSwitchService->switchDatabaseByDomain($domain);
        }
    }
}
