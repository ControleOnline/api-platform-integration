<?php

namespace ControleOnline\Controller\ClickSign;

use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\RequestPayloadService;
use ControleOnline\Service\WebhookWorker\WorkerEnv;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Clicksign webhook (api-platform-integration#494). Clicksign sends no user token: the only proof of origin is the
 * Content-Hmac header ("sha256=" + HMAC-SHA256 of the raw body with the account secret). The secret is global
 * (WEBHOOK_SECRET_CLICKSIGN, same value as webhook-receiver, comma separated for more than one account), so the route
 * is public and refuses anything unsigned: 503 without secret, 401 with a missing or wrong signature, never 2xx.
 *
 * The query string (e.g. company=7, kept by the receiver and the worker) is not read here: the event is stored in the
 * tenant of the API host, like every webhook replayed by the worker.
 */
class ClickSignController extends AbstractController
{
    public const SECRET_ENV = 'WEBHOOK_SECRET_CLICKSIGN';
    public const SIGNATURE_HEADER = 'Content-Hmac';

    protected static $logger;

    public function __construct(
        private LoggerService $loggerService,
        private RequestPayloadService $requestPayloadService,
    ) {
        self::$logger = $loggerService->getLogger('ClickSign');
    }

    #[Route('/webhook/clicksign', name: 'clicksign_webhook', methods: ['POST'])]
    public function handleClickSignWebhook(
        Request $request,
        IntegrationService $integrationService
    ): Response {
        $rawInput = $request->getContent();
        $secrets = array_filter(array_map('trim', explode(',', WorkerEnv::get(self::SECRET_ENV))));
        if ($secrets === []) {
            return new JsonResponse(['error' => 'clicksign secret not configured'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (!self::signedByAny($rawInput, (string) $request->headers->get(self::SIGNATURE_HEADER, ''), $secrets)) {
            return new JsonResponse(['error' => 'invalid signature'], Response::HTTP_UNAUTHORIZED);
        }

        $event = $this->requestPayloadService->decodeJsonContent($rawInput);
        $integrationService->addIntegration($rawInput, 'ClickSign');
        self::$logger->info('Evento enviado para a fila', ['event' => $event]);

        return new JsonResponse(['accepted'], Response::HTTP_ACCEPTED);
    }

    /** @param list<string> $secrets */
    private static function signedByAny(string $body, string $given, array $secrets): bool
    {
        $given = strtolower(trim($given));
        if ($given === '') {
            return false;
        }
        foreach ($secrets as $secret) {
            if (hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $given)) {
                return true;
            }
        }

        return false;
    }
}
