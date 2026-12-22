<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationsApi;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Notifications (webhooks) of Mercado Livre (api-platform-integration#436). The webhook itself is POST /oauth/mercadolivre/notifications
 * (unchanged route, answers 200 and queues the event in the integration table). Here the seller reads and operates what was received:
 * - GET  .../notifications/topics?days=                      topics understood, how each is handled, counts, what to mark in the ML panel;
 * - GET  .../notifications?topic=&status=&attention=&since=&limit=&offset=   events received (queued|processing|processed|error|pending);
 * - GET  .../notifications/{eventId}                         one event with the reaction of the system;
 * - POST .../notifications/{eventId}/retry                   puts a failed event back in the queue; replies before/after;
 * - GET  .../notifications/missed-feeds?topic=&limit=&offset=  what Mercado Livre could not deliver (kept 2 days; read-only);
 * - POST .../notifications/missed-feeds/reprocess {topic?}    passes the missed notifications through the same queue (idempotent).
 */
class NotificationsController extends AbstractController
{
    private const BAD_REQUEST = ['invalid_topic', 'invalid_status', 'invalid_date', 'invalid_event_id', 'app_not_configured', 'seller_not_configured'];
    private const NOT_FOUND = ['event_not_found'];
    private const CONFLICT = ['event_not_failed'];
    private const BASE = '/marketplace/integrations/mercadolivre/notifications';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreNotificationsApi $notifications,
    ) {}

    #[Route(self::BASE . '/topics', name: 'marketplace_integrations_mercadolivre_notification_topics', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function topics(Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->notifications->getTopics($seller, (int) $request->query->get('days', 7)));
    }

    #[Route(self::BASE . '/missed-feeds', name: 'marketplace_integrations_mercadolivre_notification_missed', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function missed(Request $request): JsonResponse
    {
        $topic = $request->query->has('topic') ? (string) $request->query->get('topic') : null;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->notifications->getMissedFeeds($c, $seller, $this->mercadoLivreService->getApplicationId($c), $topic, (int) $request->query->get('limit', 50), (int) $request->query->get('offset', 0)));
    }

    #[Route(self::BASE . '/missed-feeds/reprocess', name: 'marketplace_integrations_mercadolivre_notification_missed_reprocess', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function reprocessMissed(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $topic = isset($payload['topic']) ? (string) $payload['topic'] : null;

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->notifications->reprocessMissedFeeds($c, $seller, $this->mercadoLivreService->getApplicationId($c), $topic));
    }

    #[Route(self::BASE, name: 'marketplace_integrations_mercadolivre_notifications', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function list(Request $request): JsonResponse
    {
        $q = $request->query;
        $opt = static fn (string $k): ?string => $q->has($k) ? (string) $q->get($k) : null;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->notifications->listEvents($seller, $opt('topic'), $opt('status'), filter_var($q->get('attention', false), FILTER_VALIDATE_BOOLEAN), $opt('since'), (int) $q->get('limit', 30), (int) $q->get('offset', 0)));
    }

    #[Route(self::BASE . '/{eventId}', name: 'marketplace_integrations_mercadolivre_notification', methods: ['GET'], requirements: ['eventId' => '\d{1,19}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function event(string $eventId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->notifications->getEvent($seller, $eventId));
    }

    #[Route(self::BASE . '/{eventId}/retry', name: 'marketplace_integrations_mercadolivre_notification_retry', methods: ['POST'], requirements: ['eventId' => '\d{1,19}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function retry(string $eventId, Request $request): JsonResponse
    {
        return $this->run($request, $this->payload($request), fn (People $c, string $seller): array => $this->notifications->retryEvent($seller, $eventId));
    }

    /** @param array<string, mixed> $payload */
    private function run(Request $request, array $payload, callable $action): JsonResponse
    {
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);
        if (empty($state['connected'])) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $seller = (string) ($state['user_id'] ?? '');
        if (preg_match('/^\d+$/', $seller) !== 1) {
            return new JsonResponse(['success' => false, 'error' => 'seller_not_configured'], Response::HTTP_BAD_REQUEST);
        }
        $result = $action($company, $seller);

        return new JsonResponse($result, $this->status($result));
    }

    /** @param array<string, mixed> $result */
    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';

        return match (true) {
            in_array($error, self::BAD_REQUEST, true) => Response::HTTP_BAD_REQUEST,
            in_array($error, self::NOT_FOUND, true) => Response::HTTP_NOT_FOUND,
            in_array($error, self::CONFLICT, true) => Response::HTTP_CONFLICT,
            default => Response::HTTP_BAD_GATEWAY,
        };
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function resolveCompany(Request $request, array $payload): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$companyId) {
            return null;
        }

        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }
}
