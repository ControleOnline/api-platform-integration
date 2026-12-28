<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Service\Marketplace\ChannelStockSettings;
use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpConnectionStore;
use ControleOnline\Service\Amazon\AmazonSpOAuthState;
use ControleOnline\Service\Client\AmazonSpClient;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Amazon SP-API connection per company: Seller Central consent (OAuth website
 * workflow), LWA token lifecycle and tenant-scoped API calls.
 */
class AmazonSpService
{
    public const APP_CONTEXT = AmazonSpConnectionStore::APP_CONTEXT;
    /** Amazon requires the redirect URI to be pre-registered, so it is fixed and the tenant travels in the state. */
    public const OAUTH_CALLBACK_PATH = '/oauth/amazon/return';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AmazonSpClient $amazonSpClient,
        private readonly AmazonSpConnectionStore $store,
        private readonly AmazonSpOAuthState $oauthState,
        private readonly ?ChannelStockSettings $stockSettings = null,
    ) {
    }

    public function buildAuthorizationPage(People $provider, string $apiBaseUrl, ?string $returnUrl = null, ?string $appDomain = null): array
    {
        // Fail early: never sign a return_url the callback would refuse (open redirect).
        if ($returnUrl !== null && $returnUrl !== '' && !OAuthReturnUrlGuard::isAllowed($returnUrl, $appDomain)) {
            return ['success' => false, 'error' => 'invalid_return_url'];
        }
        $appId = $this->store->appCredential($provider, AmazonSpConnectionStore::APPLICATION_ID);
        if ($appId === '') {
            return ['success' => false, 'error' => 'missing_application_id', 'message' => 'Configure OAUTH_AMAZON_APPLICATION_ID.'];
        }
        $redirectUri = OAuthRedirectBase::resolve($apiBaseUrl) . self::OAUTH_CALLBACK_PATH;
        $state = $this->oauthState->encode([
            'provider_id' => (int) $provider->getId(),
            'app_domain' => $appDomain,
            'return_url' => $returnUrl,
            'redirect_uri' => $redirectUri,
        ]);
        $built = $this->amazonSpClient->buildAuthorizationUrl($appId, $redirectUri, $state);

        return ['success' => true, 'authorization_url' => $built['authorization_url'], 'redirect_uri' => $redirectUri];
    }

    /** @return array<string, mixed>|null the verified state payload */
    public function readOAuthState(string $state): ?array
    {
        return $this->oauthState->decode($state);
    }

    public function connectViaOAuthCode(array $statePayload, string $code, string $sellingPartnerId): array
    {
        $returnUrl = (string) ($statePayload['return_url'] ?? '') ?: '/integrations-page';
        $provider = $this->entityManager->find(People::class, (int) ($statePayload['provider_id'] ?? 0));
        if (!$provider instanceof People) {
            return ['success' => false, 'error' => 'invalid_provider', 'return_url' => $returnUrl];
        }
        $sellingPartnerId = trim($sellingPartnerId);
        $owner = $this->store->findCompanyBySellerId($sellingPartnerId);
        if ($owner instanceof People && (int) $owner->getId() !== (int) $provider->getId()) {
            // One seller account belongs to one company: never share it across tenants.
            return ['success' => false, 'error' => 'seller_already_linked', 'return_url' => $returnUrl];
        }
        $clientId = $this->store->appCredential($provider, AmazonSpConnectionStore::CLIENT_ID);
        $clientSecret = $this->store->appCredential($provider, AmazonSpConnectionStore::CLIENT_SECRET);
        if ($clientId === '' || $clientSecret === '') {
            return ['success' => false, 'error' => 'missing_client_config', 'return_url' => $returnUrl];
        }
        $token = $this->amazonSpClient->exchangeAuthorizationCode($clientId, $clientSecret, trim($code), (string) ($statePayload['redirect_uri'] ?? ''));
        $refreshToken = trim((string) ($token['refresh_token'] ?? ''));
        if (empty($token['success']) || $refreshToken === '') {
            $this->store->storeState($provider, ['last_error_code' => $token['error'] ?? 'token_exchange_failed']);

            return ['success' => false, 'error' => 'token_exchange_failed', 'return_url' => $returnUrl];
        }
        $this->store->storeConnection($provider, $refreshToken, $sellingPartnerId);
        $this->store->storeAccessToken($provider, (string) $token['access_token'], (int) ($token['expires_in'] ?? 3600));
        $this->store->storeState($provider, ['connected_at' => date('Y-m-d H:i:s'), 'last_error_code' => null]);

        return ['success' => true, 'return_url' => $returnUrl, 'seller_id' => $sellingPartnerId];
    }

    public function getConnectionStatus(People $provider): array
    {
        $state = $this->store->state($provider);

        return [
            'connected' => $this->store->isConnected($provider),
            'seller_id' => $this->store->sellerId($provider) ?: null,
            'region' => $this->store->region($provider),
            'marketplace_ids' => $this->store->marketplaceIds($provider),
            'connected_at' => $state['connected_at'] ?? null,
            'last_orders_import_at' => $state['last_orders_import_at'] ?? null,
            'last_stock_feed_id' => $state['last_stock_feed_id'] ?? null,
            'last_error_code' => $state['last_error_code'] ?? null,
            // false = the platform app credentials are not set yet: the screen shows "Integração em homologação".
            'configured' => $this->store->platformConfigured($provider),
            'token_expires_at' => $this->isoTime($this->store->accessTokenExpiresAt($provider)),
            'key' => 'amazon',
            'label' => 'Amazon',
        ] + ($this->stockSettings?->describe($provider, 'amazon') ?? []);
    }

    public function saveStockInventory(People $provider, int $inventoryId): array
    {
        return $this->stockSettings?->save($provider, 'amazon', $inventoryId) ?? ['success' => false, 'error' => 'config_unavailable'];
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
     * Tenant-scoped SP-API call. The access token is refreshed through LWA when
     * missing/expired and once more if Amazon rejects it as unauthorized.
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
        $region = $this->store->region($provider);
        $result = $this->amazonSpClient->request($method, $region, $path, $token, $options);
        if (in_array($result['status'], [401, 403], true) && ($result['error'] ?? '') === 'Unauthorized') {
            $token = $this->refreshAccessToken($provider);
            if ($token !== '') {
                $result = $this->amazonSpClient->request($method, $region, $path, $token, $options);
            }
        }

        return $result;
    }

    public function sellerId(People $provider): string
    {
        return $this->store->sellerId($provider);
    }

    /** @return list<string> */
    public function marketplaceIds(People $provider): array
    {
        return $this->store->marketplaceIds($provider);
    }

    public function store(): AmazonSpConnectionStore
    {
        return $this->store;
    }

    public function client(): AmazonSpClient
    {
        return $this->amazonSpClient;
    }

    private function refreshAccessToken(People $provider): string
    {
        $token = $this->amazonSpClient->refreshAccessToken(
            $this->store->appCredential($provider, AmazonSpConnectionStore::CLIENT_ID),
            $this->store->appCredential($provider, AmazonSpConnectionStore::CLIENT_SECRET),
            $this->store->refreshToken($provider)
        );
        if (empty($token['success'])) {
            $this->store->storeState($provider, ['last_error_code' => $token['error'] ?? 'token_refresh_failed']);

            return '';
        }
        $accessToken = (string) $token['access_token'];
        $this->store->storeAccessToken($provider, $accessToken, (int) ($token['expires_in'] ?? 3600));

        return $accessToken;
    }
}
