<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreCatalogEligibilityApi;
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
 * Catalog eligibility and opt-in of Mercado Livre listings (api-platform-integration#428):
 * - GET  .../catalog-eligibility?item_ids=MLB1,MLB2   eligibility of up to 20 listings (read only);
 * - POST .../items/{itemId}/catalog-optin             opt-in {catalog_product_id, variation_id?}; answers before/after.
 */
class CatalogEligibilityController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreCatalogEligibilityApi $eligibility,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/catalog-eligibility', name: 'marketplace_integrations_mercadolivre_catalog_eligibility', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function read(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if (!$this->connected($company)) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $ids = array_filter(array_map('trim', explode(',', (string) $request->query->get('item_ids', ''))), static fn (string $id): bool => $id !== '');
        $result = $this->eligibility->read($company, array_values($ids));

        return new JsonResponse($result, $this->status($result));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/catalog-optin', name: 'marketplace_integrations_mercadolivre_item_catalog_optin', methods: ['POST'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function optIn(string $itemId, Request $request): JsonResponse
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
        $product = isset($payload['catalog_product_id']) && is_string($payload['catalog_product_id']) ? $payload['catalog_product_id'] : '';
        $variation = is_numeric($payload['variation_id'] ?? null) ? (int) $payload['variation_id'] : null;
        $result = $this->eligibility->optIn($company, $itemId, $product, $variation);

        return new JsonResponse($result, $this->status($result));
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

        return in_array($result['error'] ?? '', ['invalid_item_id', 'too_many_items', 'invalid_catalog_product_id', 'invalid_variation_id', 'variation_required', 'unknown_variation'], true)
            ? Response::HTTP_BAD_REQUEST
            : (($result['error'] ?? '') === 'not_ready_for_optin' ? Response::HTTP_CONFLICT : Response::HTTP_BAD_GATEWAY);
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
