<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Shopee;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuthReturnUrlGuard;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\ShopeeService;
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
        private readonly ShopeeService $shopeeService,
        private readonly DatabaseSwitchService $databaseSwitchService,
        private readonly DomainService $domainService,
    ) {
    }

    #[Route('/integrations/shopee/authorization-page', name: 'integrations_shopee_authorization_page', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function getAuthorizationPage(Request $request): JsonResponse
    {
        try {
            $payload = $this->parseJsonBody($request);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $appDomain = $this->resolveStateAppDomain($payload);
        if ($appDomain === null) {
            return new JsonResponse(['error' => 'app_domain_mismatch'], Response::HTTP_BAD_REQUEST);
        }

        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $returnUrl = $payload['return_url'] ?? $request->query->get('return_url');
        $result = $this->shopeeService->buildAuthorizationPage(
            $provider,
            $request->getSchemeAndHttpHost(),
            is_string($returnUrl) ? $returnUrl : null,
            $appDomain
        );

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    #[Route('/integrations/shopee/status', name: 'integrations_shopee_status', methods: ['GET', 'POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function status(Request $request): JsonResponse
    {
        try {
            $payload = $request->getMethod() === 'POST' ? $this->parseJsonBody($request) : [];
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->shopeeService->getConnectionStatus($provider));
    }

    #[Route('/integrations/shopee/stock-inventory', name: 'integrations_shopee_stock_inventory', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function stockInventory(Request $request): JsonResponse
    {
        try {
            $payload = $this->parseJsonBody($request);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $result = $this->shopeeService->saveStockInventory($provider, (int) ($payload['inventory_id'] ?? 0));

        return new JsonResponse($result, !empty($result['success']) ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    #[Route('/integrations/shopee/disconnect', name: 'integrations_shopee_disconnect', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function disconnect(Request $request): JsonResponse
    {
        try {
            $payload = $this->parseJsonBody($request);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->shopeeService->disconnect($provider));
    }

    /** Shopee redirects here with our signed state plus code and shop_id. */
    #[Route('/oauth/shopee/return', name: 'integrations_shopee_oauth_callback', methods: ['GET'])]
    public function callback(Request $request): RedirectResponse
    {
        $state = $this->shopeeService->readOAuthState((string) $request->query->get('state', ''));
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
        if ((string) $request->query->get('main_account_id', '') !== '' && (string) $request->query->get('shop_id', '') === '') {
            // Main-account (merchant) authorization covers many shops; only single-shop authorization is supported.
            return $this->redirectWithStatus($returnUrl, false, 'main_account_not_supported');
        }
        $code = trim((string) $request->query->get('code', ''));
        $shopId = (int) $request->query->get('shop_id', 0);
        if ($code === '' || $shopId <= 0) {
            return $this->redirectWithStatus($returnUrl, false, 'missing_code');
        }
        $result = $this->shopeeService->connectViaOAuthCode($state, $code, $shopId);

        return $this->redirectWithStatus($returnUrl, !empty($result['success']), $result['error'] ?? null);
    }

    /** Only relative paths or the tenant app domain are valid targets (no open redirect). */
    private function safeReturnUrl(string $returnUrl, string $appDomain): string
    {
        // Shared guard blocks "/\evil.com" and control-char tricks (open redirect).
        return OAuthReturnUrlGuard::resolve($returnUrl, $appDomain);
    }

    private function redirectWithStatus(string $returnUrl, bool $success, ?string $error): RedirectResponse
    {
        $query = ['shopee_oauth' => $success ? 'success' : 'error'] + ($success || !$error ? [] : ['shopee_error' => $error]);

        return new RedirectResponse($returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . http_build_query($query));
    }

    /**
     * The callback switches to the tenant stored in the state, so the state must carry the tenant
     * the request was authorized against (DomainService), never a client-chosen domain. A payload
     * app_domain that differs from it is rejected (null) to block cross-tenant shop binding.
     *
     * @param array<string, mixed> $payload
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

    /**
     * @return array<string, mixed>
     */
    private function parseJsonBody(Request $request): array
    {
        $raw = $request->getContent();
        if ($raw === '' || $raw === false) {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Invalid JSON');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveProvider(Request $request, array $payload = []): ?People
    {
        $providerId = $payload['provider_id']
            ?? $payload['company_id']
            ?? $request->query->get('provider_id')
            ?? $request->query->get('company_id');

        $userPeople = $this->getAuthenticatedPeople();
        if (!$providerId) {
            return $userPeople;
        }

        $provider = $this->entityManager->getRepository(People::class)->find((int) $providerId);
        if (!$provider instanceof People || !$userPeople) {
            return null;
        }

        if ($userPeople->getId() === $provider->getId() || $this->peopleService->canAccessCompany($provider, $userPeople)) {
            return $provider;
        }

        return null;
    }

    private function getAuthenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        if (is_object($user) && method_exists($user, 'getPeople')) {
            $people = $user->getPeople();

            return $people instanceof People ? $people : null;
        }

        return null;
    }
}
