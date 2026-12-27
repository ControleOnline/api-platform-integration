<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\ProductAssistant\ProductAssistantRules;
use ControleOnline\Service\ProductAssistant\ProductAssistantService;
use ControleOnline\Service\ProductAssistant\ProductAssistantSettingsService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Product assistant (app-community#2141, api-platform-integration#564): the floating scanner button of the
 * apps and the PCP displays. scan resolves a product code or label into product, stock, bought, purchase
 * suggestion, suppliers and last purchases; settings is the per company + app configuration. Same company
 * access rule as the picking endpoints (the user's own people or a company they can access).
 */
class ProductAssistantController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly ProductAssistantService $assistant,
        private readonly ProductAssistantSettingsService $settings,
    ) {}

    #[Route('/product-assistant/scan', name: 'product_assistant_scan', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function scan(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request->query->get('company_id'));
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'company_not_found'], Response::HTTP_BAD_REQUEST);
        }

        // Always 200: "unknown code" is an answer the assistant shows, not an error.
        return new JsonResponse($this->assistant->scan($company, (string) $request->query->get('code', '')));
    }

    #[Route('/product-assistant/settings', name: 'product_assistant_settings', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function getSettings(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request->query->get('company_id'));
        $app = ProductAssistantRules::normalizeApp((string) $request->query->get('app', ''));
        if (!$company instanceof People || $app === '') {
            return new JsonResponse(['error' => $company instanceof People ? 'app_required' : 'company_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->settings->get($company, $app));
    }

    #[Route('/product-assistant/settings', name: 'product_assistant_settings_save', methods: ['PUT'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function saveSettings(Request $request): JsonResponse
    {
        $content = trim((string) $request->getContent());
        $payload = $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
        $company = $this->resolveCompany($payload['company_id'] ?? null);
        $app = ProductAssistantRules::normalizeApp((string) ($payload['app'] ?? ''));
        if (!$company instanceof People || $app === '') {
            return new JsonResponse(['error' => $company instanceof People ? 'app_required' : 'company_not_found'], Response::HTTP_BAD_REQUEST);
        }

        try {
            return new JsonResponse($this->settings->save($company, $app, $payload));
        } catch (AccessDeniedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
        }
    }

    private function resolveCompany(mixed $rawId): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId($rawId);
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
