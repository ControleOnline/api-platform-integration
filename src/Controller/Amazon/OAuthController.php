<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Amazon;

use ControleOnline\Entity\People;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\OAuthReturnUrlGuard;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

class OAuthController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly AmazonSpService $amazonSpService,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly \ControleOnline\Service\DomainService $domainService,
    ) {
    }

    #[Route('/integrations/amazon/authorization-page', name: 'integrations_amazon_authorization_page', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function getAuthorizationPage(Request $request): JsonResponse
    {
        $payload = $this->jsonBody($request);
        $appDomain = $this->resolveStateAppDomain($payload);
        if ($appDomain === null) {
            return new JsonResponse(['error' => 'app_domain_mismatch'], Response::HTTP_BAD_REQUEST);
        }
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->amazonSpService->buildAuthorizationPage(
            $provider,
            $request->getSchemeAndHttpHost(),
            is_string($payload['return_url'] ?? null) ? $payload['return_url'] : null,
            $appDomain
        );

        return new JsonResponse($result, !empty($result['success']) ? 200 : 400);
    }

    /** Seller Central redirects here with state, selling_partner_id and spapi_oauth_code. */
    #[Route('/oauth/amazon/return', name: 'integrations_amazon_oauth_callback', methods: ['GET'])]
    public function callback(Request $request): RedirectResponse
    {
        $state = $this->amazonSpService->readOAuthState((string) $request->query->get('state', ''));
        if ($state === null) {
            return $this->redirectWithStatus('/integrations-page', false, 'invalid_state');
        }
        $returnUrl = $this->safeReturnUrl((string) ($state['return_url'] ?? ''), (string) ($state['app_domain'] ?? ''));
        try {
            $appDomain = trim((string) ($state['app_domain'] ?? ''));
            if ($appDomain !== '') {
                $this->databaseSwitchService->switchDatabaseByDomain($appDomain);
            }
        } catch (\Throwable) {
            return $this->redirectWithStatus('/integrations-page', false, 'invalid_app_domain');
        }
        $code = trim((string) $request->query->get('spapi_oauth_code', ''));
        $sellerId = trim((string) $request->query->get('selling_partner_id', ''));
        if ($code === '' || $sellerId === '') {
            return $this->redirectWithStatus($returnUrl, false, 'missing_code');
        }
        $result = $this->amazonSpService->connectViaOAuthCode($state, $code, $sellerId);

        return $this->redirectWithStatus($returnUrl, !empty($result['success']), $result['error'] ?? null);
    }

    #[Route('/integrations/amazon/status', name: 'integrations_amazon_status', methods: ['GET', 'POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function status(Request $request): JsonResponse
    {
        $payload = $request->getMethod() === 'POST' ? $this->jsonBody($request) : [];
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->amazonSpService->getConnectionStatus($provider));
    }

    #[Route('/integrations/amazon/stock-inventory', name: 'integrations_amazon_stock_inventory', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function stockInventory(Request $request): JsonResponse
    {
        $payload = $this->jsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->amazonSpService->saveStockInventory($provider, (int) ($payload['inventory_id'] ?? 0));

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    #[Route('/integrations/amazon/disconnect', name: 'integrations_amazon_disconnect', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function disconnect(Request $request): JsonResponse
    {
        $payload = $this->jsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->amazonSpService->disconnect($provider));
    }

    /** Only relative paths or the tenant app domain are valid targets (no open redirect). */
    private function safeReturnUrl(string $returnUrl, string $appDomain): string
    {
        // Shared guard blocks "/\evil.com" and control-char tricks (open redirect).
        return OAuthReturnUrlGuard::resolve($returnUrl, $appDomain);
    }

    private function redirectWithStatus(string $returnUrl, bool $success, ?string $error): RedirectResponse
    {
        $query = ['amazon_oauth' => $success ? 'success' : 'error'] + ($success || !$error ? [] : ['amazon_error' => $error]);

        return new RedirectResponse($returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . http_build_query($query));
    }

    private function jsonBody(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '[]', true);

        return is_array($data) ? $data : [];
    }

    private function resolveProvider(Request $request, array $payload): ?People
    {
        $id = (int) ($payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('company_id') ?? 0);
        $user = $this->security->getToken()?->getUser();
        $userPeople = (is_object($user) && method_exists($user, 'getPeople')) ? $user->getPeople() : null;
        if (!$userPeople instanceof People) {
            return null;
        }
        if ($id <= 0) {
            return $userPeople;
        }
        $provider = $this->entityManager->find(People::class, $id);
        if (!$provider instanceof People) {
            return null;
        }
        if ($provider->getId() === $userPeople->getId() || $this->peopleService->canAccessCompany($provider, $userPeople)) {
            return $provider;
        }

        return null;
    }

    /**
     * The callback switches to the tenant stored in the state, so the state must carry the tenant
     * the request was authorized against (DomainService), never a client-chosen domain. A payload
     * app_domain that differs from it is rejected (null) to block cross-tenant seller binding.
     */
    private function resolveStateAppDomain(array $payload): ?string
    {
        $tenantDomain = strtolower(trim((string) $this->domainService->getDomain()));
        $requested = $payload['app_domain'] ?? null;
        if ($requested === null || $requested === '') {
            return $tenantDomain;
        }
        if (!is_string($requested)) {
            return null;
        }
        $requested = strtolower(trim($requested));
        $requestedHost = str_contains($requested, '//') ? (string) parse_url($requested, PHP_URL_HOST) : $requested;

        return $requestedHost === $tenantDomain ? $tenantDomain : null;
    }
}
