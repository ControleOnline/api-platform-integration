<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreCompetitionService;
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
 * "Perdendo para concorrência" of the Mercado Livre catalog listings (api-platform-integration#413):
 * - GET  .../items/{itemId}/price-to-win   live reading of one listing (offers=1 adds the catalog offers);
 * - GET  .../competition                   stored readings of the company: summary + rows (?status=losing|sharing_first_place|winning|no_data);
 * - POST .../competition/sync              reads the linked listings now (oldest reading first, limit).
 * Nothing here changes a price.
 */
class CompetitionController extends AbstractController
{
    /** Request budget of a manual sync; the scheduled routine has its own. */
    private const SYNC_SECONDS = 45;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreCompetitionService $competition,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/price-to-win', name: 'marketplace_integrations_mercadolivre_item_price_to_win', methods: ['GET'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function item(string $itemId, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if (!$this->connected($company)) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $offers = filter_var($request->query->get('offers', false), FILTER_VALIDATE_BOOLEAN);
        $result = $this->competition->readItem($company, $itemId, $offers);

        return new JsonResponse($result, $this->status($result));
    }

    #[Route('/marketplace/integrations/mercadolivre/competition', name: 'marketplace_integrations_mercadolivre_competition', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function report(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $status = $request->query->get('status');

        return new JsonResponse($this->competition->report($company, is_string($status) ? $status : null));
    }

    #[Route('/marketplace/integrations/mercadolivre/competition/sync', name: 'marketplace_integrations_mercadolivre_competition_sync', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function sync(Request $request): JsonResponse
    {
        $content = trim((string) $request->getContent());
        $payload = $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if (!$this->connected($company)) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $limit = is_numeric($payload['limit'] ?? null) ? (int) $payload['limit'] : 100;
        $result = $this->competition->syncCompany($company, $limit, time() + self::SYNC_SECONDS);

        return new JsonResponse($result);
    }

    private function connected(People $company): bool
    {
        return !empty($this->mercadoLivreService->getStoredIntegrationState($company)['connected']);
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }

        return ($result['error'] ?? '') === 'invalid_item_id' ? Response::HTTP_BAD_REQUEST : Response::HTTP_BAD_GATEWAY;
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
