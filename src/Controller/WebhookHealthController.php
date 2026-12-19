<?php

namespace ControleOnline\Controller;

use ControleOnline\Service\WebhookReceipt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Webhook receipt health for the C3PO monitor (api-platform-integration#390).
 *
 * GET /webhook/health/ifood and /webhook/health/99food answer 200 while an
 * authenticated webhook was received within the absence threshold
 * (WEBHOOK_IFOOD_MAX_AGE_SECONDS / WEBHOOK_99FOOD_MAX_AGE_SECONDS), and 503
 * when nothing was received yet or the last receipt is older than the
 * threshold. The body carries only the integration, event type and receipt
 * timestamps: no secrets, no customer data.
 */
class WebhookHealthController extends AbstractController
{
    #[Route('/webhook/health/{integration}', name: 'webhook_health', methods: ['GET'], requirements: ['integration' => 'ifood|99food'])]
    public function health(string $integration): Response
    {
        $maxAge = WebhookReceipt::maxAgeSeconds($integration);
        $last = WebhookReceipt::last($integration);

        if (null === $last) {
            return new JsonResponse([
                'integration' => $integration,
                'status' => 'down',
                'last_received_at' => null,
                'age_seconds' => null,
                'max_age_seconds' => $maxAge,
                'error' => 'no webhook received yet',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $ok = $last['age_seconds'] <= $maxAge;

        return new JsonResponse([
            'integration' => $integration,
            'status' => $ok ? 'ok' : 'down',
            'event_type' => $last['event_type'],
            'last_received_at' => date(DATE_ATOM, $last['last_received_at']),
            'age_seconds' => $last['age_seconds'],
            'max_age_seconds' => $maxAge,
        ], $ok ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
