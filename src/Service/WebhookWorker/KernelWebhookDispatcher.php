<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Processes a stored event with the handler that used to receive it, in the same process: the stored
 * request (method, path, query, headers incl. signature, raw body) is rebuilt and handed to the Symfony
 * kernel. The routes, tenant resolution and signature validation are the current ones, and the handlers
 * that capture (Mercado Livre, GitHub...) write the tenant `integration` row exactly as before
 * (WebhookCaptureService::capture, later integrate through the Messenger worker).
 *
 * A 2xx means the row is committed in MySQL: the event may leave Firebase. The execution comes after, from
 * the `integration` table: the worker asks for it (stored(), TenantRowExecutor) and Messenger is the reserve.
 *
 * The request host comes from WEBHOOK_REPLAY_TARGET (e.g. https://api.controleonline.com) because
 * tenants are resolved from it.
 */
final class KernelWebhookDispatcher implements WebhookDispatcher
{
    public const REPLAY_HEADER = 'X-Webhook-Inbox-Replay';

    /** @var array<string, array{domain: string, rows: list<int>}> rows stored by each event */
    private array $stored = [];

    /** @param (\Closure(Request): string)|null $domainOf tenant domain of the rebuilt request (TenantRowExecutor) */
    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly string $target,
        private readonly ?\Closure $domainOf = null,
    ) {
    }

    /** @return array{domain: string, rows: list<int>}|null what the worker has to execute for the event */
    public function stored(string $id): ?array
    {
        return $this->stored[$id] ?? null;
    }

    public function dispatch(string $id, array $event): array
    {
        $target = rtrim($this->target, '/');
        $query = (string) ($event['query'] ?? '');
        $uri = $target . '/' . ltrim((string) ($event['path'] ?? ''), '/') . ($query !== '' ? '?' . $query : '');
        $request = Request::create($uri, (string) ($event['method'] ?? 'POST'), [], [], [], [], StoredRequest::body($event));
        foreach ((array) ($event['headers'] ?? []) as $name => $value) {
            $request->headers->set((string) $name, (string) $value);
        }
        $request->headers->set(self::REPLAY_HEADER, $id);

        WebhookIntegrationScope::begin($id);
        try {
            $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
            $scope = WebhookIntegrationScope::end();
            if ($scope['rows'] !== [] && DispatchOutcome::isSuccess($response->getStatusCode())) {
                $this->stored[$id] = ['domain' => $scope['domain'] ?? ($this->domainOf === null ? $request->getHost() : ($this->domainOf)($request)), 'rows' => $scope['rows']];
            }
            if ($this->kernel instanceof \Symfony\Component\HttpKernel\TerminableInterface) {
                $this->kernel->terminate($request, $response);
            }
        } catch (\Throwable $exception) {
            return [0, $exception->getMessage()];
        } finally {
            WebhookIntegrationScope::end();
        }
        $status = $response->getStatusCode();

        return [$status, $status >= 200 && $status < 300 ? '' : mb_substr((string) $response->getContent(), 0, 300)];
    }
}
