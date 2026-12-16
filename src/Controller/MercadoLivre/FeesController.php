<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreFeesService;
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
 * "Taxas e custos" of the Mercado Livre integration screen and "Custos e margem" of the product
 * (api-platform-integration#251). Downloading the fees is a queued job (ml_fees_sync): "Atualizar agora" only
 * records it; the imports worker runs it and the screen follows the job.
 */
class FeesController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreFeesService $feesService,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/fees', name: 'marketplace_integrations_mercadolivre_fees', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function fees(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->feesService->getSettings($company));
    }

    #[Route('/marketplace/integrations/mercadolivre/fees/settings', name: 'marketplace_integrations_mercadolivre_fees_settings', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function saveSettings(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->feesService->saveSettings($company, $payload));
    }

    #[Route('/marketplace/integrations/mercadolivre/fees/refresh', name: 'marketplace_integrations_mercadolivre_fees_refresh', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function refresh(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->feesService->enqueue($company, $this->getAuthenticatedPeople()), Response::HTTP_ACCEPTED);
    }

    #[Route('/marketplace/integrations/mercadolivre/products/{id}/costs', name: 'marketplace_integrations_mercadolivre_product_costs', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function productCosts(int $id, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->feesService->productCosts($company, $id);

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
    }

    #[Route('/marketplace/integrations/mercadolivre/products/{id}/packaging', name: 'marketplace_integrations_mercadolivre_product_packaging', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function productPackaging(int $id, Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->feesService->saveProductPackaging($company, $id, $payload['cost'] ?? null);

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
    }

    private function parseJsonBody(Request $request): array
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
        $userPeople = $this->getAuthenticatedPeople();
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }

    private function getAuthenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }
}
