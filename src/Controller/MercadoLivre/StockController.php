<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use ControleOnline\Service\Marketplace\Jobs\MercadoLivreStockLoadJob;
use ControleOnline\Service\Marketplace\Jobs\MercadoLivreStockPreviewJob;
use ControleOnline\Service\MercadoLivre\MercadoLivreStockService;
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
 * "Estoque inicial" of the Mercado Livre integration screen (api-platform-integration#175): link the ERP
 * warehouses to the ML stock types, then queue the preview and the load (#176: nothing heavy in the request;
 * the imports worker runs them and the screen follows the job).
 */
class StockController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreStockService $stockService,
        private readonly MarketplaceJobService $jobService,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/stock/setup', name: 'marketplace_integrations_mercadolivre_stock_setup', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function setup(Request $request): JsonResponse
    {
        $provider = $this->resolveProvider($request, []);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->stockService->getSetup($provider));
    }

    #[Route('/marketplace/integrations/mercadolivre/stock/setup', name: 'marketplace_integrations_mercadolivre_stock_setup_save', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function saveSetup(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->stockService->saveMapping($provider, $payload);

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    #[Route('/marketplace/integrations/mercadolivre/stock/initial/preview', name: 'marketplace_integrations_mercadolivre_stock_initial_preview', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function preview(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if ($this->stockService->getMapping($provider) === null) {
            return new JsonResponse(['success' => false, 'error' => 'missing_mapping'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(
            $this->jobService->enqueue($provider, MercadoLivreStockPreviewJob::TYPE, [], $this->getAuthenticatedPeople()),
            Response::HTTP_ACCEPTED
        );
    }

    #[Route('/marketplace/integrations/mercadolivre/stock/initial/apply', name: 'marketplace_integrations_mercadolivre_stock_initial_apply', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function apply(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        if (!in_array($payload['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            return new JsonResponse(['success' => false, 'error' => 'confirmation_required'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->stockService->getMapping($provider) === null) {
            return new JsonResponse(['success' => false, 'error' => 'missing_mapping'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(
            $this->jobService->enqueue($provider, MercadoLivreStockLoadJob::TYPE, [], $this->getAuthenticatedPeople()),
            Response::HTTP_ACCEPTED
        );
    }

    private function parseJsonBody(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function resolveProvider(Request $request, array $payload): ?People
    {
        $providerId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$providerId) {
            return null;
        }

        $provider = $this->entityManager->getRepository(People::class)->find($providerId);
        $userPeople = $this->getAuthenticatedPeople();
        if (!$provider instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $provider->getId() || $this->peopleService->canAccessCompany($provider, $userPeople)
            ? $provider
            : null;
    }

    private function getAuthenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }
}
