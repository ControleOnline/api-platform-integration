<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Webhook;

use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\WebhookBatchProcessor;
use ControleOnline\Service\WebhookWorker\WebhookWorkerRuntime;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use ControleOnline\Service\WebhookWorker\WorkerSignature;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal endpoint of the separate webhook worker (api-community#1086): the worker (VPS Locaweb, no
 * database credential) sends a batch of complete events read from Firestore; the API runs the current
 * handlers, consolidates in the central database and answers which Firestore operations to apply.
 * Contract: WebhookBatchProcessor.
 *
 * Under ^/webhook/ (PUBLIC_ACCESS in api-community) but authenticated by WorkerSignature with
 * WEBHOOK_WORKER_API_SECRET; without a usable secret the route answers 404 (feature off).
 * The webhook-receiver never stores this route (unknown path = 404 there).
 */
final class WorkerBatchController
{
    public function __construct(
        private readonly ConsolidationStore $consolidation,
        private readonly WebhookWorkerRuntime $runtime,
    ) {
    }

    #[Route('/webhook/internal/v1/events', name: 'webhook_worker_batch_v1', methods: ['POST'])]
    public function process(Request $request): Response
    {
        $secret = WorkerEnv::get('WEBHOOK_WORKER_API_SECRET');
        if (!WorkerSignature::usableSecret($secret)) {
            return new JsonResponse(['error' => 'not found'], Response::HTTP_NOT_FOUND);
        }
        $body = (string) $request->getContent();
        if (!WorkerSignature::verify(
            $secret,
            (string) $request->headers->get(WorkerSignature::TIMESTAMP_HEADER, ''),
            (string) $request->headers->get(WorkerSignature::SIGNATURE_HEADER, ''),
            $body,
        )) {
            return new JsonResponse(['error' => 'invalid signature'], Response::HTTP_UNAUTHORIZED);
        }

        // The worker may give up waiting; finishing the batch keeps consolidation and answer consistent
        // (a lost answer is harmless: the next batch finds the consolidation row and only deletes).
        ignore_user_abort(true);
        set_time_limit(300);

        $target = WorkerEnv::get('WEBHOOK_REPLAY_TARGET') ?: $request->getSchemeAndHttpHost();
        [$status, $json] = WebhookBatchProcessor::handle(
            json_decode($body, true),
            $this->runtime->dispatcher($target),
            $this->consolidation,
            $this->runtime->afterEvent(),
        );

        return new JsonResponse($json, $status);
    }
}
