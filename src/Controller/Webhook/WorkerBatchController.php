<?php

namespace ControleOnline\Controller\Webhook;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use ControleOnline\Service\WebhookWorker\TenantRowExecutor;
use ControleOnline\Service\WebhookWorker\WorkerAuth;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use ControleOnline\Service\WebhookWorker\WorkerIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal, versioned endpoint of the webhook worker (api-platform-integration#455). Under /webhook/
 * because that prefix skips the user authentication; it has its own (secret + source IP or Google identity, WorkerAuth).
 * "delete" means the `integration` row is committed; it comes with "execute": {domain, rows}, which the
 * worker sends to POST /webhook/internal/v1/execute after deleting the event, waiting for the end.
 *   200 {"rows": {"<id>": "done"|"retry"|"failed"|"busy"}}   retry = failed, Messenger runs it again later
 *
 * POST /webhook/internal/v1/batch   {"events": [{provider, id, method, path, query, headers, body,
 *                                    bodyEncoding, attempts, lastAttemptAt?, receivedAt}]}
 *   200 {"results": [{provider, id, action: delete|retry|keep, attempts?, status?, error?}], "summary": {...}}
 *   events being processed by another request come back as "keep"   503 WEBHOOKS_CONSUME_ENABLED != 1
 */
class WorkerBatchController extends AbstractController
{
    public function __construct(
        private readonly BatchProcessor $processor,
        private readonly HttpKernelInterface $httpKernel,
        private readonly EntityManagerInterface $entityManager,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly WorkerIdentity $workerIdentity,
        private readonly TenantRowExecutor $rowExecutor,
    ) {
    }

    #[Route('/webhook/internal/v1/execute', name: 'webhook_worker_execute', methods: ['POST'])]
    public function execute(Request $request): JsonResponse
    {
        $auth = WorkerAuth::check($request, $this->workerIdentity->email(...));
        if ($auth !== 200) {
            return new JsonResponse(['error' => 'refused'], $auth);
        }
        $payload = json_decode((string) $request->getContent(), true);
        $domain = is_array($payload) ? ($payload['domain'] ?? null) : null;
        $rows = is_array($payload) && is_array($payload['rows'] ?? null) ? array_values(array_filter($payload['rows'], 'is_int')) : [];
        if (!is_string($domain) || $domain === '' || $rows === []) {
            return new JsonResponse(['error' => 'domain and rows are required'], 400);
        }
        try {
            $states = $this->rowExecutor->execute($domain, array_slice($rows, 0, 100), microtime(true) + (int) (WorkerEnv::get('WEBHOOK_BATCH_SECONDS') ?: 25));
        } finally {
            $this->databaseSwitchService->switchBackToOriginalDatabase();
            $this->entityManager->clear();
        }

        return new JsonResponse(['rows' => (object) $states]);
    }

    #[Route('/webhook/internal/v1/batch', name: 'webhook_worker_batch', methods: ['POST'])]
    public function batch(Request $request): JsonResponse
    {
        $auth = WorkerAuth::check($request, $this->workerIdentity->email(...));
        if ($auth !== 200) {
            return new JsonResponse(['error' => 'refused'], $auth);
        }
        if (!WorkerEnv::enabled('WEBHOOKS_CONSUME_ENABLED')) {
            return new JsonResponse(['error' => 'worker disabled'], 503);
        }
        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload['events'] ?? null)) {
            return new JsonResponse(['error' => 'events is required'], 400);
        }

        // One lock per slice of event ids: a trigger and the sweep never run the same event in parallel,
        // and different events do not wait for each other. Events of a busy slice are answered "keep".
        $locks = [];
        $events = [];
        $busy = [];
        $factory = new LockFactory(new FlockStore());
        foreach (array_values($payload['events']) as $event) {
            $slice = substr((string) (is_array($event) ? ($event['id'] ?? '') : ''), 0, 2);
            $locks[$slice] ??= $factory->createLock('webhooks-event-' . $slice, 600);
            if ($locks[$slice]->isAcquired() || $locks[$slice]->acquire()) {
                $events[] = $event;
            } elseif (is_array($event)) {
                $busy[] = ['provider' => (string) ($event['provider'] ?? ''), 'id' => (string) ($event['id'] ?? ''), 'action' => 'keep'];
            }
        }
        try {
            // Host the handlers see: the API's own (WEBHOOK_REPLAY_TARGET overrides it).
            $target = WorkerEnv::get('WEBHOOK_REPLAY_TARGET') ?: $request->getSchemeAndHttpHost();

            $answer = $this->processor->process(
                $events,
                new KernelWebhookDispatcher($this->httpKernel, $target, $this->rowExecutor->domainOf(...)),
                function (): void {
                    $this->databaseSwitchService->switchBackToOriginalDatabase();
                    $this->entityManager->clear();
                },
                (int) (WorkerEnv::get('WEBHOOK_BATCH_SECONDS') ?: 25),
            );
            $answer['results'] = array_merge($answer['results'], $busy);

            return new JsonResponse($answer);
        } finally {
            foreach ($locks as $lock) {
                if ($lock->isAcquired()) {
                    $lock->release();
                }
            }
        }
    }
}
