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
 * With a runner, the rows are processed here, right after the handler wrote them: the answer is only a
 * success when they are closed. Without it they are left to the Messenger worker.
 *
 * The request host comes from WEBHOOK_REPLAY_TARGET (e.g. https://api.controleonline.com) because
 * tenants are resolved from it.
 */
final class KernelWebhookDispatcher implements WebhookDispatcher
{
    public const REPLAY_HEADER = 'X-Webhook-Inbox-Replay';

    public function __construct(private readonly HttpKernelInterface $kernel, private readonly string $target, private readonly ?IntegrationRowRunner $runner = null)
    {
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

        if ($this->runner !== null) {
            WebhookIntegrationScope::begin($id);
        }
        $processing = [200, ''];
        try {
            $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
            $scope = WebhookIntegrationScope::end();
            if (DispatchOutcome::isSuccess($response->getStatusCode())) {
                $processing = $this->runner?->run($request, $scope['rows'], $scope['domain']) ?? $processing;
            }
            if ($this->kernel instanceof \Symfony\Component\HttpKernel\TerminableInterface) {
                $this->kernel->terminate($request, $response);
            }
        } catch (\Throwable $exception) {
            return [0, $exception->getMessage()];
        } finally {
            WebhookIntegrationScope::end();
        }
        if ($processing[0] !== 200) {
            return $processing;
        }
        $status = $response->getStatusCode();

        return [$status, $status >= 200 && $status < 300 ? '' : mb_substr((string) $response->getContent(), 0, 300)];
    }
}
