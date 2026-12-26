<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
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
 * Pricing automation (minimum/maximum price) of a Mercado Livre listing (api-platform-integration#427).
 * GET reads the automation and the available rules; PUT sets min_price/max_price (creates the automation when
 * the listing has none) and DELETE removes the automation; both writes answer with before/after.
 */
class PricingAutomationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/pricing-automation', name: 'marketplace_integrations_mercadolivre_item_pricing_automation', methods: ['GET'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function read(string $itemId, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->mercadoLivreService->mcpGetPricingAutomation($company, strtoupper($itemId));

        return new JsonResponse($result, $this->status($result));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/pricing-automation', name: 'marketplace_integrations_mercadolivre_item_pricing_automation_set', methods: ['PUT'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function set(string $itemId, Request $request): JsonResponse
    {
        $content = trim((string) $request->getContent());
        $payload = $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if (!is_numeric($payload['min_price'] ?? null)) {
            return new JsonResponse(['success' => false, 'error' => 'invalid_min_price', 'message' => 'min_price é obrigatório.'], Response::HTTP_BAD_REQUEST);
        }
        // Absent/null max_price keeps the current maximum; any other non-numeric value is a client error.
        $rawMax = $payload['max_price'] ?? null;
        if ($rawMax !== null && !is_numeric($rawMax)) {
            return new JsonResponse(['success' => false, 'error' => 'invalid_max_price', 'message' => 'max_price deve ser numérico.'], Response::HTTP_BAD_REQUEST);
        }
        $max = $rawMax === null ? null : (float) $rawMax;
        $rule = isset($payload['rule_id']) && is_string($payload['rule_id']) ? $payload['rule_id'] : null;

        $result = $this->mercadoLivreService->mcpSetPricingAutomation($company, strtoupper($itemId), (float) $payload['min_price'], $max, $rule);

        return new JsonResponse($result, $this->status($result));
    }

    #[Route('/marketplace/integrations/mercadolivre/items/{itemId}/pricing-automation', name: 'marketplace_integrations_mercadolivre_item_pricing_automation_remove', methods: ['DELETE'], requirements: ['itemId' => '[A-Za-z]{3}\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function remove(string $itemId, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->mercadoLivreService->mcpRemovePricingAutomation($company, strtoupper($itemId));

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }

        return in_array($result['error'] ?? '', ['invalid_item_id', 'invalid_min_price', 'invalid_max_price', 'no_rule_available'], true)
            ? Response::HTTP_BAD_REQUEST
            : Response::HTTP_BAD_GATEWAY;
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
