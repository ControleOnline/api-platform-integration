<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Service\Marketplace\ChannelStockSettings;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\ShopeeClient;
use ControleOnline\Service\Shopee\ShopeeConnectionStore;
use ControleOnline\Service\Shopee\ShopeeOAuthState;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shopee shop connection per company: shop authorization (auth_partner), token
 * lifecycle (4h access token, rotating 30-day refresh token) and tenant-scoped
 * signed API calls. Tokens never leave this service and the store.
 */
class ShopeeService
{
    public const APP_CONTEXT = ShopeeConnectionStore::APP_CONTEXT;
    public const OAUTH_CALLBACK_PATH = '/oauth/shopee/return';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopeeClient $shopeeClient,
        private readonly ShopeeConnectionStore $store,
        private readonly ShopeeOAuthState $oauthState,
        private readonly ?ChannelStockSettings $stockSettings = null,
    ) {
    }

    public function getMarketplaceKey(): string
    {
        return self::APP_CONTEXT;
    }

    public function buildAuthorizationPage(People $provider, string $apiBaseUrl, ?string $returnUrl = null, ?string $appDomain = null): array
    {
        // Fail early: never sign a return_url the callback would refuse (open redirect).
        if ($returnUrl !== null && $returnUrl !== '' && !OAuthReturnUrlGuard::isAllowed($returnUrl, $appDomain)) {
            return ['success' => false, 'error' => 'invalid_return_url'];
        }
        $partnerId = $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_ID);
        $partnerKey = $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_KEY);
        if ($partnerId === '' || $partnerKey === '') {
            return [
                'success' => false,
                'error' => 'missing_partner_config',
                'message' => 'Configure OAUTH_SHOPEE_PARTNER_ID and OAUTH_SHOPEE_PARTNER_KEY.',
            ];
        }
        $state = $this->oauthState->encode([
            'provider_id' => (int) $provider->getId(),
            'app_domain' => $appDomain,
            'return_url' => $returnUrl,
        ]);
        // Shopee appends code and shop_id to this URL, keeping our signed state.
        $redirectUri = \ControleOnline\Service\OAuthRedirectBase::resolve($apiBaseUrl, 'OAUTH_SHOPEE_REDIRECT_BASE') . self::OAUTH_CALLBACK_PATH . '?' . http_build_query(['state' => $state]);
        $built = $this->shopeeClient->buildAuthorizationUrl($partnerId, $partnerKey, $redirectUri);

        return ['success' => true, 'authorization_url' => $built['authorization_url'], 'redirect_uri' => $redirectUri];
    }

    /** @return array<string, mixed>|null the verified state payload */
    public function readOAuthState(string $state): ?array
    {
        return $this->oauthState->decode($state);
    }

    public function connectViaOAuthCode(array $statePayload, string $code, int $shopId): array
    {
        $returnUrl = (string) ($statePayload['return_url'] ?? '') ?: '/integrations-page';
        $provider = $this->entityManager->find(People::class, (int) ($statePayload['provider_id'] ?? 0));
        if (!$provider instanceof People) {
            return ['success' => false, 'error' => 'invalid_provider', 'return_url' => $returnUrl];
        }
        if ($shopId <= 0 || trim($code) === '') {
            return ['success' => false, 'error' => 'missing_code', 'return_url' => $returnUrl];
        }
        $owner = $this->store->findCompanyByShopId($shopId);
        if ($owner instanceof People && (int) $owner->getId() !== (int) $provider->getId()) {
            // One shop belongs to one company: never share it across tenants.
            return ['success' => false, 'error' => 'shop_already_linked', 'return_url' => $returnUrl];
        }
        $token = $this->shopeeClient->exchangeToken(
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_ID),
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_KEY),
            trim($code),
            $shopId
        );
        $refreshToken = trim((string) ($token['refresh_token'] ?? ''));
        if (empty($token['success']) || $refreshToken === '') {
            $this->store->storeState($provider, ['last_error_code' => $token['error'] ?? 'token_exchange_failed']);

            return ['success' => false, 'error' => 'token_exchange_failed', 'return_url' => $returnUrl];
        }
        $this->store->storeShopId($provider, $shopId);
        $this->store->storeTokens($provider, (string) $token['access_token'], $refreshToken, (int) ($token['expire_in'] ?? 14400));
        $this->store->storeState($provider, ['connected_at' => date('Y-m-d H:i:s'), 'last_error_code' => null]);

        return ['success' => true, 'return_url' => $returnUrl, 'shop_id' => $shopId];
    }

    public function getConnectionStatus(People $provider): array
    {
        $state = $this->store->state($provider);
        $shopId = $this->store->shopId($provider);

        return [
            'connected' => $this->store->isConnected($provider),
            'shop_id' => $shopId > 0 ? (string) $shopId : null,
            'connected_at' => $state['connected_at'] ?? null,
            'last_orders_import_at' => $state['last_orders_import_at'] ?? null,
            'last_stock_sync_at' => $state['last_stock_sync_at'] ?? null,
            'last_error_code' => $state['last_error_code'] ?? null,
            'data_source' => 'local_config',
            // false = the platform app credentials are not set yet: the screen shows "Integração em homologação".
            'configured' => $this->store->hasPartnerCredentials($provider),
            'token_expires_at' => $this->isoTime($this->store->accessTokenExpiresAt($provider)),
            'key' => 'shopee',
            'label' => 'Shopee',
        ] + ($this->stockSettings?->describe($provider, 'shopee') ?? []);
    }

    public function saveStockInventory(People $provider, int $inventoryId): array
    {
        return $this->stockSettings?->save($provider, 'shopee', $inventoryId) ?? ['success' => false, 'error' => 'config_unavailable'];
    }

    private function isoTime(?int $timestamp): ?string
    {
        return $timestamp === null ? null : date('c', $timestamp);
    }

    public function disconnect(People $provider): array
    {
        $this->store->clearConnection($provider);

        return ['success' => true, 'connected' => false];
    }

    /**
     * Tenant-scoped signed call. The access token is refreshed when missing/expired
     * and once more if Shopee rejects it as invalid.
     */
    public function call(People $provider, string $method, string $path, array $options = []): array
    {
        if (!$this->store->isConnected($provider)) {
            return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'not_connected'];
        }
        $token = $this->store->cachedAccessToken($provider) ?: $this->refreshAccessToken($provider);
        if ($token === '') {
            return ['success' => false, 'status' => 0, 'data' => [], 'error' => 'token_refresh_failed'];
        }
        $result = $this->shopeeClient->request($method, $path, $this->credentials($provider, $token), $options);
        if (in_array($result['error'] ?? '', ShopeeClient::TOKEN_ERRORS, true)) {
            $token = $this->refreshAccessToken($provider);
            if ($token !== '') {
                $result = $this->shopeeClient->request($method, $path, $this->credentials($provider, $token), $options);
            }
        }

        return $result;
    }

    /** Image upload to the Shopee media space with the app credentials of the company. */
    public function uploadImage(People $provider, string $content, string $filename): array
    {
        return $this->shopeeClient->uploadImage(
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_ID),
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_KEY),
            $content,
            $filename
        );
    }

    public function store(): ShopeeConnectionStore
    {
        return $this->store;
    }

    private function credentials(People $provider, string $accessToken): array
    {
        return [
            'partner_id' => $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_ID),
            'partner_key' => $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_KEY),
            'access_token' => $accessToken,
            'shop_id' => (string) $this->store->shopId($provider),
        ];
    }

    private function refreshAccessToken(People $provider): string
    {
        $token = $this->shopeeClient->refreshToken(
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_ID),
            $this->store->appCredential($provider, ShopeeConnectionStore::PARTNER_KEY),
            $this->store->refreshToken($provider),
            $this->store->shopId($provider)
        );
        if (empty($token['success'])) {
            // Expired refresh token (30 days) means the seller must authorize the shop again.
            $this->store->storeState($provider, ['last_error_code' => $token['error'] ?? 'token_refresh_failed']);

            return '';
        }
        $accessToken = (string) $token['access_token'];
        $this->store->storeTokens($provider, $accessToken, trim((string) ($token['refresh_token'] ?? '')), (int) ($token['expire_in'] ?? 14400));

        return $accessToken;
    }
}
