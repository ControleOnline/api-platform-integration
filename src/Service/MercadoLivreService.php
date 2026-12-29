<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Category;
use ControleOnline\Entity\Config;
use ControleOnline\Entity\ExtraData;
use ControleOnline\Entity\ExtraFields;
use ControleOnline\Entity\File;
use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductCategory;
use ControleOnline\Entity\ProductFile;
use ControleOnline\Entity\ProductShowcase;
use ControleOnline\Entity\ProductInventory;
use ControleOnline\Entity\ProductShowcaseItem;
use ControleOnline\Entity\ProductUnity;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationReactor;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotifications;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderStatus;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use ControleOnline\Service\Marketplace\MarketplaceIntegrationHandlerInterface;
use ControleOnline\Service\Marketplace\MarketplaceIntegrationStateProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class MercadoLivreService implements MarketplaceIntegrationHandlerInterface, MarketplaceIntegrationStateProviderInterface
{
    private const APP_CONTEXT = 'MercadoLivre';
    private ?MercadoLivre\MercadoLivreListingService $listingService = null;
    private ?MercadoLivre\MercadoLivrePricingAutomationApi $pricingAutomationApi = null;
    private const CONFIG_ACCESS_TOKEN = 'mercado-livre-access-token';
    private const CONFIG_REFRESH_TOKEN = 'mercado-livre-refresh-token';
    private const CONFIG_USER_ID = 'mercado-livre-user-id';
    private const CONFIG_SHOP_DOMAIN = 'mercado-livre-shop-domain';
    private const CONFIG_CLIENT_ID = 'OAUTH_MERCADO_LIVRE_CLIENT_ID';
    private const CONFIG_CLIENT_SECRET = 'OAUTH_MERCADO_LIVRE_CLIENT_SECRET';
    private const DEFAULT_SHOP_SOURCE = 'mercado-livre';
    private const CONFIG_MODULE_NAME = 'integration';
    private const STATUS_COLORS = [
        'waiting payment' => '#9e9e9e',
        'paid' => '#ff9800',
        'ready to ship' => '#2196f3',
        'shipped' => '#3f51b5',
        'delivered' => '#4caf50',
        'not delivered' => '#e91e63',
        'returned' => '#795548',
        'canceled' => '#f44336',
    ];

    protected static $logger;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly ConfigService $configService,
        private readonly ExtraDataService $extraDataService,
        private readonly FileService $fileService,
        private readonly PeopleService $peopleService,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly StatusService $statusService,
        private readonly LoggerService $loggerService,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?MercadoLivre\MercadoLivreStockService $stockService = null,
        private readonly ?MercadoLivre\MercadoLivreProductMergeService $productMerge = null,
        private readonly ?Picking\ProductBarcodeService $productBarcodes = null,
        private readonly ?MercadoLivre\MercadoLivreInvoiceService $invoiceService = null,
        private readonly ?MercadoLivre\MercadoLivreLabelCacheService $labelCache = null,
        private readonly ?MercadoLivre\MercadoLivreBuyerRegistry $buyerRegistry = null,
        private readonly ?MercadoLivreNotificationReactor $notificationReactor = null,
    ) {
        self::$logger = $this->loggerService->getLogger(self::APP_CONTEXT);
        // Every ML API call (orders, webhooks, stock, labels) renews an expired
        // access token through here; before this only product import did.
        $this->mercadoLivreClient->setTokenRefresher(
            fn (People $provider): bool => $this->refreshProviderAccessToken($provider)
        );
    }

    public function getMarketplaceKey(): string
    {
        return self::APP_CONTEXT;
    }

    public function integrate(Integration $integration): ?Order
    {
        $body = $this->decodeJson($integration->getBody());
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : $body;
        $provider = $integration->getPeople() ?? $this->resolveProviderFromPayload($payload);

        return $this->runAsProviderAdmin($provider, fn (): ?Order => $this->integrateBody($integration, $body));
    }

    /**
     * Webhooks and queued imports run without a logged user, but catalog writes (products and categories created
     * from an order item) require a company management grant. Runs $fn as an enabled owner/manager of the
     * provider when there is no authenticated user, restoring the previous token afterwards.
     */
    public function runAsProviderAdmin(?People $provider, callable $fn): mixed
    {
        if (!$provider instanceof People || $this->tokenStorage === null || $this->tokenStorage->getToken()?->getUser() !== null) {
            return $fn();
        }

        $user = $this->findProviderAdminUser($provider);
        if ($user === null) {
            return $fn();
        }

        $previous = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'mercadolivre_sync', $user->getRoles()));
        try {
            return $fn();
        } finally {
            $this->tokenStorage->setToken($previous);
        }
    }

    private function findProviderAdminUser(People $provider): ?\ControleOnline\Entity\User
    {
        $links = $this->entityManager->getRepository(\ControleOnline\Entity\PeopleLink::class)->findBy(
            ['company' => $provider, 'linkType' => ['owner', 'manager'], 'enable' => true],
            ['id' => 'ASC']
        );
        foreach ($links as $link) {
            $user = $this->entityManager->getRepository(\ControleOnline\Entity\User::class)->findOneBy(['people' => $link->getPeople()]);
            if ($user instanceof \ControleOnline\Entity\User) {
                return $user;
            }
        }

        return null;
    }

    private function integrateBody(Integration $integration, array $body): ?Order
    {
        $action = strtolower(trim((string) ($body['action'] ?? '')));

        if ($action === 'products_import') {
            $this->handleQueuedProductImport($integration, $body);

            return null;
        }

        return $this->handleWebhookCapture($integration);
    }

    public function getStoredIntegrationState(People $provider): array
    {
        $accessToken = $this->readConfigValue($provider, self::CONFIG_ACCESS_TOKEN);
        $userId = $this->readConfigValue($provider, self::CONFIG_USER_ID);
        $state = $this->getProviderState($provider);

        return array_merge([
            'key' => 'mercadolivre',
            'label' => 'Mercado Livre',
            'connected' => $accessToken !== '' && $userId !== '',
            'remote_connected' => $accessToken !== '' && $userId !== '',
            'auth_available' => $accessToken !== '',
            'user_id' => $userId !== '' ? $userId : null,
            'seller_id' => $userId !== '' ? $userId : null,
            'imported_product_count' => $this->countImportedProducts($provider),
            'last_sync_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
        ], $state);
    }

    public function getCatalogSyncStatus(People $provider): array
    {
        $state = $this->getStoredIntegrationState($provider);

        return [
            'key' => 'mercadolivre',
            'label' => 'Mercado Livre',
            'connected' => (bool) ($state['connected'] ?? false),
            'synced_product_count' => (int) ($state['imported_product_count'] ?? 0),
            'last_sync_at' => $state['last_sync_at'] ?? null,
            'last_error_code' => $state['last_error_code'] ?? null,
            'last_error_message' => $state['last_error_message'] ?? null,
        ];
    }

    /** Nickname of the connected ML account (read once from /users/me and kept in the provider state). */
    private function withAccountNickname(People $provider, array $state): array
    {
        if (empty($state['connected']) || !empty($state['nickname'])) {
            return $state;
        }
        try {
            $user = $this->mercadoLivreClient->getCurrentUser($provider);
        } catch (\Throwable) {
            return $state;
        }
        $nickname = is_array($user) ? trim((string) ($user['nickname'] ?? '')) : '';
        if ($nickname === '') {
            return $state;
        }
        $this->storeProviderState($provider, ['nickname' => $nickname]);
        $state['nickname'] = $nickname;

        return $state;
    }

    public function buildIntegrationDetail(People $provider, string $apiBaseUrl, string $appDomain): array
    {
        $state = $this->withAccountNickname($provider, $this->getStoredIntegrationState($provider));
        // OAuth internals never go to the screen.
        unset($state['oauth_pkce']);
        $shopShowcase = $this->findShopShowcase($provider);
        $oauthCallbackUrl = $this->buildOAuthCallbackUrl($apiBaseUrl, $appDomain);
        $notificationUrl = WebhookBaseUrl::resolve($apiBaseUrl) . '/oauth/mercadolivre/notifications';

        return [
            'provider' => [
                'id' => $provider->getId(),
                'name' => method_exists($provider, 'getName') ? $provider->getName() : null,
            ],
            'integration' => $state,
            'webhook' => [
                'url' => $notificationUrl,
                'oauth_url' => $notificationUrl,
            ],
            'oauth' => [
                'callback_url' => $oauthCallbackUrl,
                'authorization_endpoint' => '/marketplace/integrations/mercadolivre/authorization-page',
                'client_configured' => $this->resolveClientId($provider) !== ''
                    && $this->resolveClientSecret($provider) !== '',
            ],
            'configs' => [
                self::CONFIG_USER_ID => $this->readConfigValue($provider, self::CONFIG_USER_ID),
                self::CONFIG_REFRESH_TOKEN => $this->maskValue($this->readConfigValue($provider, self::CONFIG_REFRESH_TOKEN)),
                self::CONFIG_ACCESS_TOKEN => $this->maskValue($this->readConfigValue($provider, self::CONFIG_ACCESS_TOKEN)),
                self::CONFIG_SHOP_DOMAIN => $this->readConfigValue($provider, self::CONFIG_SHOP_DOMAIN),
            ],
            'shop_showcase' => $shopShowcase instanceof ProductShowcase ? [
                'id' => $shopShowcase->getId(),
                'name' => $shopShowcase->getName(),
                'domain' => $shopShowcase->getPeopleDomain()?->getDomain(),
                'active' => $shopShowcase->isActive(),
            ] : null,
            'showcases' => $this->listImportShowcases($provider),
        ];
    }

    public function buildAuthorizationPage(
        People $provider,
        string $apiBaseUrl,
        ?string $returnUrl = null,
        ?string $appDomain = null,
    ): array
    {
        $clientId = $this->resolveClientId($provider);
        if ($clientId === '') {
            return [
                'success' => false,
                'error' => 'missing_client_id',
                'message' => 'Client ID do Mercado Livre nao configurado.',
            ];
        }

        $appDomain = $this->normalizeOAuthDomain($appDomain);
        if ($appDomain === '') {
            return [
                'success' => false,
                'error' => 'missing_app_domain',
                'message' => 'Dominio da aplicacao nao informado para autorizacao Mercado Livre.',
            ];
        }

        $redirectUri = $this->resolveOAuthRedirectUri($apiBaseUrl, $appDomain);
        $pkce = $this->createPkceState($provider, $redirectUri);
        $state = $this->encodeOAuthState([
            'provider_id' => $provider->getId(),
            'app_domain' => $appDomain,
            'redirect_uri' => $redirectUri,
            'return_url' => $returnUrl,
            'oauth_nonce' => $pkce['nonce'],
            'issued_at' => time(),
        ]);

        return array_merge([
            'success' => true,
            'state' => $state,
        ], $this->mercadoLivreClient->buildAuthorizationUrl($clientId, $redirectUri, $state, [
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ]));
    }

    public function resolveOAuthAppDomain(string $state, ?string $callbackAppDomain = null): string
    {
        $payload = $this->decodeOAuthState($state);
        if ($payload === null) {
            throw new \InvalidArgumentException('Estado OAuth invalido.');
        }

        $stateAppDomain = $this->normalizeOAuthDomain($payload['app_domain'] ?? null);
        $callbackAppDomain = $this->normalizeOAuthDomain($callbackAppDomain);
        if ($stateAppDomain === '') {
            throw new \InvalidArgumentException('Dominio da aplicacao ausente no estado OAuth.');
        }

        if ($callbackAppDomain !== '' && $callbackAppDomain !== $stateAppDomain) {
            throw new \InvalidArgumentException('Dominio do callback nao confere com o estado OAuth.');
        }

        return $stateAppDomain;
    }

    public function resolveOAuthReturnUrl(string $state): string
    {
        $payload = $this->decodeOAuthState($state);
        if ($payload === null) {
            throw new \InvalidArgumentException('Estado OAuth invalido.');
        }

        return $this->normalizeReturnUrl($payload['return_url'] ?? null);
    }

    public function connectViaOAuthCode(
        string $code,
        string $state,
        string $redirectUri,
        ?string $callbackAppDomain = null,
    ): array
    {
        $payload = $this->decodeOAuthState($state);
        if ($payload === null) {
            return [
                'success' => false,
                'error' => 'invalid_state',
                'message' => 'Estado OAuth invalido.',
            ];
        }

        try {
            $this->resolveOAuthAppDomain($state, $callbackAppDomain);
        } catch (\InvalidArgumentException $exception) {
            return [
                'success' => false,
                'error' => $this->normalizeOAuthDomain($payload['app_domain'] ?? null) === ''
                    ? 'missing_app_domain'
                    : 'app_domain_mismatch',
                'message' => $exception->getMessage(),
                'return_url' => $this->normalizeReturnUrl($payload['return_url'] ?? null),
            ];
        }

        $provider = $this->entityManager->getRepository(People::class)->find((int) ($payload['provider_id'] ?? 0));
        if (!$provider instanceof People) {
            return [
                'success' => false,
                'error' => 'invalid_provider',
                'message' => 'Empresa da autorizacao nao encontrada.',
            ];
        }

        $clientId = $this->resolveClientId($provider);
        $clientSecret = $this->resolveClientSecret($provider);
        if ($clientId === '' || $clientSecret === '') {
            return [
                'success' => false,
                'error' => 'missing_client_config',
                'message' => 'Client ID/secret do Mercado Livre nao configurado.',
                'return_url' => $this->normalizeReturnUrl($payload['return_url'] ?? null),
            ];
        }

        $exchangeRedirectUri = $this->resolveOAuthExchangeRedirectUri($redirectUri, $payload);
        $codeVerifier = $this->resolvePkceVerifier($provider, $payload, $exchangeRedirectUri);
        if ($codeVerifier === '') {
            return [
                'success' => false,
                'error' => 'missing_code_verifier',
                'message' => 'Autorizacao Mercado Livre expirada. Inicie a conexao novamente.',
                'return_url' => $this->normalizeReturnUrl($payload['return_url'] ?? null),
            ];
        }

        $token = $this->mercadoLivreClient->exchangeAuthorizationCode($clientId, $clientSecret, trim($code), $exchangeRedirectUri, $codeVerifier);
        if (!is_array($token) || trim((string) ($token['access_token'] ?? '')) === '') {
            $exchangeError = $this->formatOAuthExchangeError($token);
            $this->storeProviderState($provider, [
                'last_error_code' => $exchangeError['code'],
                'last_error_message' => $exchangeError['message'],
            ]);

            return [
                'success' => false,
                'error' => 'token_exchange_failed',
                'message' => $exchangeError['message'],
                'provider_error' => $exchangeError['code'],
                'return_url' => $this->normalizeReturnUrl($payload['return_url'] ?? null),
            ];
        }

        $userId = trim((string) ($token['user_id'] ?? $token['seller_id'] ?? ''));
        if ($userId === '') {
            $currentUser = $this->mercadoLivreClient->requestApi('GET', '/users/me', [
                'headers' => [
                    'Authorization' => 'Bearer ' . trim((string) $token['access_token']),
                ],
            ]);
            $userId = trim((string) ($currentUser['id'] ?? ''));
        }

        $this->persistProviderConfig($provider, self::CONFIG_ACCESS_TOKEN, trim((string) $token['access_token']));
        $this->persistProviderConfig($provider, self::CONFIG_REFRESH_TOKEN, trim((string) ($token['refresh_token'] ?? '')));
        if ($userId !== '') {
            $this->persistProviderConfig($provider, self::CONFIG_USER_ID, $userId);
            $this->materializeProviderSellerId($provider, $userId);
        }

        $this->storeProviderState($provider, [
            'connected_at' => date('Y-m-d H:i:s'),
            'expires_in' => $token['expires_in'] ?? null,
            'last_error_code' => null,
            'last_error_message' => null,
            'oauth_pkce' => null,
        ]);

        return [
            'success' => true,
            'return_url' => $this->normalizeReturnUrl($payload['return_url'] ?? null),
            'user_id' => $userId !== '' ? $userId : null,
        ];
    }

    /** Removes the ML authorization of the company; imported orders, products and stock stay. */
    public function disconnect(People $provider): array
    {
        $this->persistProviderConfig($provider, self::CONFIG_ACCESS_TOKEN, '');
        $this->persistProviderConfig($provider, self::CONFIG_REFRESH_TOKEN, '');
        $this->storeProviderState($provider, [
            'connected_at' => null,
            'disconnected_at' => date('Y-m-d H:i:s'),
            'nickname' => null,
            'oauth_pkce' => null,
        ]);

        return ['success' => true];
    }

    /** MCP wrappers reuse the existing seller configuration and API client. */
    public function mcpGetCurrentUser(People $provider): array
    {
        return $this->mercadoLivreClient->getCurrentUser($provider) ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpSearchItems(People $provider, int $offset = 0, int $limit = 50): array
    {
        $userId = trim((string) ($this->getStoredIntegrationState($provider)['user_id'] ?? ''));
        if ($userId === '') {
            throw new \InvalidArgumentException('Mercado Livre seller id is not configured');
        }
        return $this->mercadoLivreClient->searchUserItems($userId, $provider, max(0, $offset), min(100, max(1, $limit)))
            ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpGetItem(People $provider, string $itemId): array
    {
        return $this->mercadoLivreClient->getItem($itemId, $provider) ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpGetItemDescription(People $provider, string $itemId): array
    {
        return $this->mercadoLivreClient->getItemDescription($itemId, $provider) ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpGetCategory(People $provider, string $categoryId): array
    {
        return $this->mercadoLivreClient->getCategory($categoryId, $provider) ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpGetOrder(People $provider, string $orderId): array
    {
        return $this->mercadoLivreClient->getOrder($orderId, $provider) ?? ['success' => false, 'error' => 'empty_response'];
    }

    public function mcpGetCategoryAttributes(People $provider, string $categoryId): array
    {
        return $this->listingService()->getCategoryAttributes($provider, $categoryId);
    }

    /**
     * Creates a listing (or only validates it). Refuses duplicated SKUs and,
     * with $pauseAfterCreate, pauses it right after creation (see MercadoLivreListingService).
     *
     * @param array<string, mixed> $item
     */
    public function mcpCreateItem(People $provider, array $item, bool $validateOnly = false, bool $pauseAfterCreate = true): array
    {
        $sellerId = trim((string) ($this->getStoredIntegrationState($provider)['user_id'] ?? ''));

        return $this->listingService()->createItem($provider, $sellerId, $item, $validateOnly, $pauseAfterCreate);
    }

    /** @param array<string, mixed> $fields */
    public function mcpUpdateItem(People $provider, string $itemId, array $fields): array
    {
        return $this->listingService()->updateItem($provider, $itemId, $fields);
    }

    public function mcpUpdateItemDescription(People $provider, string $itemId, string $plainText): array
    {
        return $this->listingService()->updateItemDescription($provider, $itemId, $plainText);
    }

    public function mcpUpdateItemStatus(People $provider, string $itemId, string $status): array
    {
        return $this->listingService()->updateItemStatus($provider, $itemId, $status);
    }

    /** Clips of a listing with moderation status (api-platform-integration#399). */
    public function mcpGetItemClips(People $provider, string $itemId): array
    {
        return $this->listingService()->getItemClips($provider, $itemId);
    }

    /** Uploads a clip (short vertical video) to an active listing (#399). */
    public function mcpUploadItemClip(People $provider, string $itemId, string $filename, string $content, ?string $siteId = null): array
    {
        return $this->listingService()->uploadItemClip($provider, $itemId, $filename, $content, $siteId);
    }

    /**
     * Sync semantics (api-platform-mcp#230): the listing must be linked to a
     * local product of this company (ExtraData MercadoLivre.id). Its local
     * stock is pushed with the existing pushProductStock (same rules as the
     * periodic sync: stock master, Full listings, status follows stock).
     * Price is not pushed: the integration has no local->ML price sync yet.
     * Not linked = clear error, nothing is sent.
     */
    public function mcpSyncItem(People $provider, string $itemId): array
    {
        $product = $this->findProductByRemoteId($itemId);
        if (!$product instanceof Product || (int) $product->getCompany()?->getId() !== (int) $provider->getId()) {
            return [
                'success' => false,
                'item_id' => $itemId,
                'error' => 'item_not_linked',
                'message' => 'Este anúncio não está vinculado a um produto local desta empresa. Importe-o com mercadolivre_import_products antes de sincronizar.',
            ];
        }

        $result = $this->pushProductStock($provider, (int) $product->getId());
        $result['price_synced'] = false;

        return $result;
    }

    /** Current pricing automation (min/max price) and available rules of a listing (#427). */
    public function mcpGetPricingAutomation(People $provider, string $itemId): array
    {
        return $this->pricingAutomationApi()->read($provider, $itemId);
    }

    /** Sets the pricing automation minimum/maximum of a listing, logging before/after (#427). */
    public function mcpSetPricingAutomation(People $provider, string $itemId, float $minimum, ?float $maximum = null, ?string $ruleId = null): array
    {
        return $this->pricingAutomationApi()->setRange($provider, $itemId, $minimum, $maximum, $ruleId);
    }

    /** Removes the pricing automation of a listing, logging before/after (#427). */
    public function mcpRemovePricingAutomation(People $provider, string $itemId): array
    {
        return $this->pricingAutomationApi()->remove($provider, $itemId);
    }

    private function pricingAutomationApi(): MercadoLivre\MercadoLivrePricingAutomationApi
    {
        return $this->pricingAutomationApi ??= new MercadoLivre\MercadoLivrePricingAutomationApi($this->mercadoLivreClient, self::$logger);
    }

    private function listingService(): MercadoLivre\MercadoLivreListingService
    {
        return $this->listingService ??= new MercadoLivre\MercadoLivreListingService($this->mercadoLivreClient);
    }

    /**
     * List recent remote order ids for the connected seller.
     *
     * @return array{success:bool,seller_id?:string,results?:list<array>,paging?:array,error?:string}
     */
    public function searchOrders(People $provider, int $offset = 0, int $limit = 50, ?string $status = null, ?int $days = null): array
    {
        $userId = $this->resolveProviderUserId($provider);
        if ($userId === '') {
            return ['success' => false, 'error' => 'missing_user_id'];
        }

        $query = [
            'offset' => max(0, $offset),
            'limit' => max(1, min(50, $limit)),
        ];
        if ($status !== null && trim($status) !== '') {
            $query['order.status'] = trim($status);
        }
        if ($days !== null && $days > 0) {
            // Backfill window, e.g. re-import the last 30 days after an outage.
            $query['order.date_created.from'] = (new \DateTimeImmutable('-' . min(365, $days) . ' days'))
                ->setTime(0, 0)
                ->format('Y-m-d\TH:i:s.000P');
        }

        $data = $this->mercadoLivreClient->searchOrders($userId, $query, $provider);
        if (!is_array($data)) {
            return ['success' => false, 'error' => 'api_error', 'seller_id' => $userId];
        }

        $results = [];
        foreach (($data['results'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $results[] = [
                'id' => $row['id'] ?? null,
                'status' => $row['status'] ?? null,
                'date_created' => $row['date_created'] ?? null,
                'total_amount' => $row['total_amount'] ?? null,
                'buyer_id' => $row['buyer']['id'] ?? null,
            ];
        }

        return [
            'success' => true,
            'seller_id' => $userId,
            'results' => $results,
            'paging' => $data['paging'] ?? null,
        ];
    }

    /**
     * Imports every ML order created between $from and $to (cancelled included) with the idempotent importer
     * (api-platform-integration#176). Stops at $deadline (unix time) and then reports incomplete = true.
     *
     * @return array{total:?int,imported:int,updated:int,failed:int,seen:int,incomplete:bool,error?:string}
     */
    public function importOrdersBetween(People $provider, \DateTimeInterface $from, \DateTimeInterface $to, ?int $deadline = null): array
    {
        $stats = ['total' => null, 'imported' => 0, 'updated' => 0, 'failed' => 0, 'seen' => 0, 'incomplete' => false];
        $userId = $this->resolveProviderUserId($provider);
        if ($userId === '') {
            return $stats + ['error' => 'missing_user_id'];
        }
        $providerId = $provider->getId();

        return $this->runAsProviderAdmin($provider, function () use ($stats, $userId, $providerId, $from, $to, $deadline): array {
            $query = [
                'order.date_created.from' => $from->format('Y-m-d\TH:i:s.000P'),
                'order.date_created.to' => $to->format('Y-m-d\TH:i:s.000P'),
                'sort' => 'date_asc',
                'limit' => 50,
            ];
            $connection = $this->entityManager->getConnection();
            for ($offset = 0; $stats['total'] === null || $offset < $stats['total']; $offset += 50) {
                if ($deadline !== null && time() >= $deadline) {
                    $stats['incomplete'] = true;
                    break;
                }
                $provider = $this->entityManager->find(People::class, $providerId);
                $data = $this->mercadoLivreClient->searchOrders($userId, $query + ['offset' => $offset], $provider);
                if (!is_array($data)) {
                    $stats['incomplete'] = true;
                    $stats['error'] = 'api_error';
                    break;
                }
                $stats['total'] = (int) ($data['paging']['total'] ?? 0);
                foreach (($data['results'] ?? []) as $row) {
                    $orderId = trim((string) ($row['id'] ?? ''));
                    if ($orderId === '') {
                        continue;
                    }
                    $stats['seen']++;
                    $exists = (bool) $connection->fetchOne(
                        "SELECT 1 FROM orders WHERE app = 'MercadoLivre' AND external_code = ?",
                        [$orderId]
                    );
                    $payload = $this->mercadoLivreClient->getOrder($orderId, $provider);
                    if (!is_array($payload)) {
                        $stats['failed']++;
                        continue;
                    }
                    try {
                        $this->importOrderPayload($payload, $provider);
                        $exists ? $stats['updated']++ : $stats['imported']++;
                    } catch (\Throwable $exception) {
                        $stats['failed']++;
                        if (!$this->entityManager->isOpen()) {
                            $stats['incomplete'] = true;
                            $stats['error'] = $exception->getMessage();

                            return $stats;
                        }
                    }
                }
                // No EntityManager::clear() here: the queued Import being processed must stay managed.
            }

            return $stats;
        });
    }

    /**
     * Fetch and import up to $limit recent orders into local Order entities.
     *
     * @return array{success:bool,imported:int,skipped:int,failed:int,orders:list<array>,error?:string}
     */
    public function importRecentOrders(People $provider, int $limit = 20, ?string $status = null, int $offset = 0, ?int $days = null): array
    {
        return $this->runAsProviderAdmin($provider, fn (): array => $this->doImportRecentOrders($provider, $limit, $status, $offset, $days));
    }

    private function doImportRecentOrders(People $provider, int $limit, ?string $status, int $offset, ?int $days): array
    {
        $limit = max(1, min(50, $limit));
        $search = $this->searchOrders($provider, $offset, $limit, $status, $days);
        if (empty($search['success'])) {
            return [
                'success' => false,
                'imported' => 0,
                'skipped' => 0,
                'failed' => 0,
                'orders' => [],
                'error' => $search['error'] ?? 'search_failed',
            ];
        }

        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $failed = 0;
        $orders = [];

        foreach (($search['results'] ?? []) as $row) {
            $orderId = trim((string) ($row['id'] ?? ''));
            if ($orderId === '') {
                $skipped++;
                continue;
            }

            // Re-importing an order refreshes its status and shipment (idempotent: items are added only once).
            $existing = $this->findOrderByRemoteId($orderId);

            $payload = $this->mercadoLivreClient->getOrder($orderId, $provider);
            if (!is_array($payload)) {
                $failed++;
                $orders[] = ['remote_id' => $orderId, 'status' => 'fetch_failed'];
                continue;
            }

            try {
                $order = $this->importOrderPayload($payload, $provider);
                if ($order instanceof \ControleOnline\Entity\Order) {
                    $existing instanceof \ControleOnline\Entity\Order ? $updated++ : $imported++;
                    $orders[] = [
                        'remote_id' => $orderId,
                        'local_id' => $order->getId(),
                        'status' => $existing instanceof \ControleOnline\Entity\Order ? 'updated' : 'imported',
                        'erp_status' => $order->getStatus()?->getStatus(),
                    ];
                } else {
                    $failed++;
                    $orders[] = ['remote_id' => $orderId, 'status' => 'import_null'];
                }
            } catch (\Throwable $e) {
                $failed++;
                $orders[] = [
                    'remote_id' => $orderId,
                    'status' => 'import_error',
                    'error' => $e::class,
                ];
            }
        }

        $this->storeProviderState($provider, [
            'last_orders_import_at' => date('Y-m-d H:i:s'),
            'last_orders_import_count' => $imported,
        ]);

        return [
            'success' => $failed === 0,
            'imported' => $imported,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'orders' => $orders,
            'paging' => $search['paging'] ?? null,
        ];
    }




    /**
     * Push available_quantity for a single ML item id (seller listing).
     *
     * @return array{success:bool,item_id:string,available_quantity:?int,error?:string,remote?:array}
     */
    public function pushItemStock(People $provider, string $itemId, int $availableQuantity): array
    {
        $itemId = trim($itemId);
        if ($itemId === '') {
            return [
                'success' => false,
                'item_id' => '',
                'available_quantity' => null,
                'error' => 'missing_item_id',
            ];
        }
        if ($availableQuantity < 0) {
            return [
                'success' => false,
                'item_id' => $itemId,
                'available_quantity' => $availableQuantity,
                'error' => 'invalid_quantity',
            ];
        }

        if ($this->readConfigValue($provider, self::CONFIG_ACCESS_TOKEN) === '') {
            return [
                'success' => false,
                'item_id' => $itemId,
                'available_quantity' => $availableQuantity,
                'error' => 'not_connected',
            ];
        }

        // Until the company switches "marketplace-stock-master" to "erp", ML is the stock master: never overwrite it.
        if ($this->stockService !== null && !$this->stockService->canPushToMarketplace($provider)) {
            return [
                'success' => false,
                'skipped' => true,
                'item_id' => $itemId,
                'available_quantity' => $availableQuantity,
                'error' => 'stock_master_is_marketplace',
            ];
        }

        // Full listings sell the stock kept in the Mercado Livre warehouse: the local stock must never overwrite it.
        $item = $this->mercadoLivreClient->getItem($itemId, $provider);
        if (is_array($item) && strtolower((string) ($item['shipping']['logistic_type'] ?? '')) === 'fulfillment') {
            return [
                'success' => true,
                'skipped' => true,
                'item_id' => $itemId,
                'available_quantity' => isset($item['available_quantity']) ? (int) $item['available_quantity'] : null,
                'error' => 'fulfillment_item',
            ];
        }

        // Same quantity in ML already: nothing to send, only keep the listing status in line with the stock (#143).
        $remoteQuantity = is_array($item) && isset($item['available_quantity']) && is_numeric($item['available_quantity'])
            ? (int) $item['available_quantity']
            : null;
        if ($remoteQuantity !== null && $remoteQuantity === $availableQuantity) {
            $statusChange = $this->syncItemStatusWithStock($provider, $itemId, $availableQuantity, $item);

            return [
                'success' => true,
                'unchanged' => true,
                'item_id' => $itemId,
                'available_quantity' => $availableQuantity,
                'status_change' => $statusChange,
                'remote' => [
                    'id' => $item['id'] ?? $itemId,
                    'status' => $item['status'] ?? null,
                    'available_quantity' => $remoteQuantity,
                ],
            ];
        }

        $remote = $this->mercadoLivreClient->updateItemAvailableQuantity($itemId, $availableQuantity, $provider);
        if (!is_array($remote)) {
            $this->storeProviderState($provider, [
                'last_error_code' => 'stock_push_failed',
                'last_error_message' => 'Falha ao atualizar estoque no Mercado Livre para ' . $itemId,
            ]);

            return [
                'success' => false,
                'item_id' => $itemId,
                'available_quantity' => $availableQuantity,
                'error' => 'api_error',
            ];
        }

        $product = $this->findProductByRemoteId($itemId);
        if ($product instanceof Product) {
            $this->extraDataService->upsertExtraDataValue(
                self::APP_CONTEXT,
                'Product',
                (int) $product->getId(),
                'available_quantity',
                (string) $availableQuantity,
                'text',
                'mercadolivre'
            );
            $this->extraDataService->upsertExtraDataValue(
                self::APP_CONTEXT,
                'Product',
                (int) $product->getId(),
                'stock_pushed_at',
                date('c'),
                'text',
                'mercadolivre'
            );
        }

        $statusChange = $this->syncItemStatusWithStock($provider, $itemId, $availableQuantity, $remote + (is_array($item) ? $item : []));

        $this->storeProviderState($provider, [
            'last_stock_push_at' => date('Y-m-d H:i:s'),
            'last_error_code' => null,
            'last_error_message' => null,
        ]);

        return [
            'success' => true,
            'status_change' => $statusChange,
            'item_id' => $itemId,
            'available_quantity' => isset($remote['available_quantity'])
                ? (int) $remote['available_quantity']
                : $availableQuantity,
            'remote' => [
                'id' => $remote['id'] ?? $itemId,
                'status' => $remote['status'] ?? null,
                'available_quantity' => $remote['available_quantity'] ?? $availableQuantity,
            ],
        ];
    }

    /**
     * Push stock for a local product linked to Mercado Livre (ExtraData id).
     * Quantity comes from argument or local inventory when available.
     *
     * @return array{success:bool,product_id:?int,item_id:?string,available_quantity:?int,error?:string}
     */
    public function pushProductStock(People $provider, int $productId, ?int $availableQuantity = null, mixed $showcaseId = null): array
    {
        $product = $this->entityManager->find(Product::class, $productId);
        if (!$product instanceof Product) {
            return [
                'success' => false,
                'product_id' => $productId,
                'item_id' => null,
                'available_quantity' => null,
                'error' => 'product_not_found',
            ];
        }

        if ((int) $product->getCompany()?->getId() !== (int) $provider->getId()) {
            return [
                'success' => false,
                'product_id' => $productId,
                'item_id' => null,
                'available_quantity' => null,
                'error' => 'product_company_mismatch',
            ];
        }

        $itemId = $this->resolveRemoteItemIdForProduct($product);
        if ($itemId === '') {
            return [
                'success' => false,
                'product_id' => $productId,
                'item_id' => null,
                'available_quantity' => null,
                'error' => 'missing_remote_item',
            ];
        }

        $showcase = null;
        if ($showcaseId !== null && trim((string) $showcaseId) !== '') {
            $showcase = $this->resolveShowcaseForImport($provider, $showcaseId);
            if (!$showcase instanceof ProductShowcase) {
                return [
                    'success' => false,
                    'product_id' => $productId,
                    'item_id' => $itemId,
                    'available_quantity' => null,
                    'error' => 'invalid_showcase',
                ];
            }
        } else {
            $showcase = $this->findDefaultMercadoLivreShowcase($provider);
        }

        if ($availableQuantity === null) {
            $availableQuantity = $this->resolveLocalAvailableQuantity($this->canonicalProduct($product), $showcase);
        }
        if ($availableQuantity === null) {
            return [
                'success' => false,
                'product_id' => $productId,
                'item_id' => $itemId,
                'available_quantity' => null,
                'error' => 'missing_quantity',
            ];
        }

        $result = $this->pushItemStock($provider, $itemId, $availableQuantity);
        $result['product_id'] = $productId;
        if ($showcase instanceof ProductShowcase) {
            $result['showcase_id'] = (int) $showcase->getId();
            $result['showcase_name'] = $showcase->getName();
        }

        return $result;
    }

    /**
     * Push stock for up to $limit products of the provider that are linked to ML.
     *
     * @return array{success:bool,pushed:int,failed:int,skipped:int,results:list<array>}
     */
    public function syncLinkedProductsStock(People $provider, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $products = $this->entityManager->getRepository(Product::class)->findBy(
            ['company' => $provider],
            ['id' => 'DESC'],
            $limit * 3
        );

        $results = [];
        $pushed = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($products as $product) {
            if (!$product instanceof Product) {
                continue;
            }
            if (count($results) >= $limit) {
                break;
            }
            $itemId = $this->resolveRemoteItemIdForProduct($product);
            if ($itemId === '') {
                continue;
            }
            $qty = $this->resolveLocalAvailableQuantity($this->canonicalProduct($product));
            if ($qty === null) {
                $skipped++;
                $results[] = [
                    'success' => false,
                    'product_id' => (int) $product->getId(),
                    'item_id' => $itemId,
                    'error' => 'missing_quantity',
                ];
                continue;
            }
            $row = $this->pushItemStock($provider, $itemId, $qty);
            $row['product_id'] = (int) $product->getId();
            $results[] = $row;
            if (!empty($row['skipped'])) {
                $skipped++;
            } elseif (!empty($row['success'])) {
                $pushed++;
            } else {
                $failed++;
            }
        }

        $this->storeProviderState($provider, [
            'last_stock_sync_at' => date('Y-m-d H:i:s'),
            'last_stock_sync_pushed' => $pushed,
            'last_stock_sync_failed' => $failed,
        ]);

        return [
            'success' => $failed === 0,
            'pushed' => $pushed,
            'failed' => $failed,
            'skipped' => $skipped,
            'results' => $results,
        ];
    }

    /**
     * Keeps the listing status in line with the ERP stock (api-platform-integration#143): stock 0 pauses an active
     * listing; stock back reactivates a listing paused for lack of stock (ML "out_of_stock") or paused by this sync.
     * A listing paused by the seller, closed or under review is never touched.
     *
     * @param array<string, mixed> $remote listing as answered by Mercado Livre (status, sub_status)
     * @return string|null "paused", "activated", "pause_failed", "activate_failed" or null when nothing changed
     */
    private function syncItemStatusWithStock(People $provider, string $itemId, int $availableQuantity, ?array $remote): ?string
    {
        if (!is_array($remote)) {
            return null;
        }
        $status = strtolower(trim((string) ($remote['status'] ?? '')));
        $subStatus = array_map(static fn ($value): string => strtolower((string) $value), (array) ($remote['sub_status'] ?? []));
        $product = $this->findProductByRemoteId($itemId);
        $pausedByErp = $product instanceof Product && trim((string) ($this->extraDataService->getExtraDataValue(
            self::APP_CONTEXT,
            'Product',
            (int) $product->getId(),
            'paused_by_erp'
        ) ?? '')) === '1';

        if ($availableQuantity === 0 && $status === 'active') {
            if (!is_array($this->mercadoLivreClient->updateItemStatus($itemId, 'paused', $provider))) {
                return 'pause_failed';
            }
            $this->markPausedByErp($product, true);

            return 'paused';
        }

        if ($availableQuantity > 0 && $status === 'paused' && ($pausedByErp || in_array('out_of_stock', $subStatus, true))) {
            if (!is_array($this->mercadoLivreClient->updateItemStatus($itemId, 'active', $provider))) {
                return 'activate_failed';
            }
            $this->markPausedByErp($product, false);

            return 'activated';
        }

        if ($pausedByErp && $status === 'active') {
            $this->markPausedByErp($product, false);
        }

        return null;
    }

    private function markPausedByErp(?Product $product, bool $paused): void
    {
        if (!$product instanceof Product) {
            return;
        }
        $this->extraDataService->upsertExtraDataValue(
            self::APP_CONTEXT,
            'Product',
            (int) $product->getId(),
            'paused_by_erp',
            $paused ? '1' : '0',
            'text',
            'mercadolivre'
        );
    }

    /**
     * Sends the ERP stock of the own warehouse ("Galpão", linked on the integration screen) to every Mercado Livre
     * listing of the company that is not Full, pausing and reactivating listings with the stock (#143).
     * Does nothing while "marketplace-stock-master" is not "erp": the owner turns the ERP -> ML stock on there.
     * Products without a stock row in the own warehouse are skipped, never sent as zero.
     */
    public function syncStockToMarketplace(People $provider): array
    {
        if ($this->stockService === null || !$this->stockService->canPushToMarketplace($provider)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        $mapping = $this->stockService->getMapping($provider);
        if ($mapping === null) {
            return ['success' => true, 'skipped' => 'missing_mapping'];
        }

        $inventoryRepository = $this->entityManager->getRepository(ProductInventory::class);
        $counts = ['pushed' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0, 'paused' => 0, 'activated' => 0];
        $errors = [];
        $products = $this->entityManager->getRepository(Product::class)->findBy(['company' => $provider], ['id' => 'ASC']);
        foreach ($products as $product) {
            if (!$product instanceof Product) {
                continue;
            }
            $itemId = $this->resolveRemoteItemIdForProduct($product);
            if ($itemId === '') {
                continue;
            }
            $row = $inventoryRepository->findOneBy(['product' => $this->canonicalProduct($product), 'inventory' => $mapping['own']]);
            if (!$row instanceof ProductInventory) {
                $counts['skipped']++;
                continue;
            }

            try {
                $result = $this->pushItemStock($provider, $itemId, max(0, (int) $row->getAvailable()));
            } catch (\Throwable $exception) {
                $result = ['success' => false, 'error' => $exception->getMessage()];
            }

            match (true) {
                !empty($result['skipped']) => $counts['skipped']++,
                !empty($result['unchanged']) => $counts['unchanged']++,
                !empty($result['success']) => $counts['pushed']++,
                default => $counts['failed']++,
            };
            if (in_array($result['status_change'] ?? null, ['paused', 'activated'], true)) {
                $counts[$result['status_change']]++;
            } elseif (in_array($result['status_change'] ?? null, ['pause_failed', 'activate_failed'], true)) {
                $counts['failed']++;
            }
            if (empty($result['success']) && count($errors) < 5) {
                $errors[] = $itemId . ': ' . (string) ($result['error'] ?? 'error');
            }
        }

        $this->storeProviderState($provider, [
            'last_stock_sync_at' => date('Y-m-d H:i:s'),
            'last_stock_sync_pushed' => $counts['pushed'],
            'last_stock_sync_failed' => $counts['failed'],
            'last_stock_sync_paused' => $counts['paused'],
            'last_stock_sync_activated' => $counts['activated'],
            'last_stock_sync_errors' => $errors,
        ]);

        return ['success' => $counts['failed'] === 0] + $counts + ['errors' => $errors];
    }

    /**
     * Same ERP -> ML stock as syncStockToMarketplace(), limited to some products: used right after a sale on another
     * channel, so the shared stock reaches Mercado Livre without waiting for the periodic routine (#613).
     *
     * @param list<int> $productIds
     */
    public function pushStockForProducts(People $provider, array $productIds): array
    {
        if ($this->stockService === null || !$this->stockService->canPushToMarketplace($provider)) {
            return ['success' => true, 'skipped' => 'stock_master_is_marketplace'];
        }
        $mapping = $this->stockService->getMapping($provider);
        if ($mapping === null) {
            return ['success' => true, 'skipped' => 'missing_mapping'];
        }
        $inventoryRepository = $this->entityManager->getRepository(ProductInventory::class);
        $counts = ['pushed' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($this->entityManager->getRepository(Product::class)->findBy(['company' => $provider, 'id' => $productIds]) as $product) {
            $itemId = $product instanceof Product ? $this->resolveRemoteItemIdForProduct($product) : '';
            $row = $itemId !== '' ? $inventoryRepository->findOneBy(['product' => $this->canonicalProduct($product), 'inventory' => $mapping['own']]) : null;
            if (!$row instanceof ProductInventory) {
                $counts['skipped']++;
                continue;
            }
            try {
                $result = $this->pushItemStock($provider, $itemId, max(0, (int) $row->getAvailable()));
            } catch (\Throwable) {
                $result = ['success' => false];
            }
            match (true) {
                !empty($result['skipped']) => $counts['skipped']++,
                !empty($result['unchanged']) => $counts['unchanged']++,
                !empty($result['success']) => $counts['pushed']++,
                default => $counts['failed']++,
            };
        }

        return ['success' => $counts['failed'] === 0] + $counts;
    }

    private function resolveRemoteItemIdForProduct(Product $product): string
    {
        $remoteId = trim((string) ($this->extraDataService->getExtraDataValue(
            self::APP_CONTEXT,
            'Product',
            (int) $product->getId(),
            'id'
        ) ?? ''));
        if ($remoteId !== '') {
            return $remoteId;
        }

        $code = trim((string) ($this->extraDataService->getExtraDataValue(
            self::APP_CONTEXT,
            'Product',
            (int) $product->getId(),
            'code'
        ) ?? ''));
        return $code;
    }

    private function resolveLocalAvailableQuantity(Product $product, ?ProductShowcase $showcase = null): ?int
    {
        if ($showcase instanceof ProductShowcase) {
            $sum = $this->sumProductAvailableOnShowcase($product, $showcase);
            if ($sum !== null) {
                return $sum;
            }
        }

        if (method_exists($product, 'getDefaultOutInventory')) {
            try {
                $inventory = $product->getDefaultOutInventory();
                if (is_object($inventory)) {
                    foreach (['getAvailable', 'getAvailableQuantity', 'getQuantity', 'getBalance'] as $method) {
                        if (method_exists($inventory, $method)) {
                            $value = $inventory->{$method}();
                            if (is_numeric($value)) {
                                return max(0, (int) $value);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        $fromExtra = trim((string) ($this->extraDataService->getExtraDataValue(
            self::APP_CONTEXT,
            'Product',
            (int) $product->getId(),
            'available_quantity'
        ) ?? ''));
        if ($fromExtra !== '' && is_numeric($fromExtra)) {
            return max(0, (int) $fromExtra);
        }

        return null;
    }

    /**
     * Sum ProductInventory.available across warehouses linked to the showcase.
     */
    private function sumProductAvailableOnShowcase(Product $product, ProductShowcase $showcase): ?int
    {
        if (!method_exists($showcase, 'getInventories')) {
            return null;
        }

        $inventories = $showcase->getInventories();
        if ($inventories === null || (method_exists($inventories, 'isEmpty') && $inventories->isEmpty())) {
            return null;
        }

        $repo = $this->entityManager->getRepository(ProductInventory::class);
        $total = 0;
        $matched = false;

        foreach ($inventories as $inventory) {
            if ($inventory === null) {
                continue;
            }
            $row = $repo->findOneBy([
                'product' => $product,
                'inventory' => $inventory,
            ]);
            if (!$row instanceof ProductInventory) {
                continue;
            }
            $matched = true;
            $total += max(0, (int) $row->getAvailable());
        }

        return $matched ? $total : null;
    }

    private function findDefaultMercadoLivreShowcase(People $provider): ?ProductShowcase
    {
        $repository = $this->entityManager->getRepository(ProductShowcase::class);
        $showcase = $repository->findOneBy([
            'company' => $provider,
            'integrationKey' => 'mercadolivre',
            'active' => true,
        ], ['id' => 'ASC']);

        return $showcase instanceof ProductShowcase ? $showcase : null;
    }

    public function importProducts(People $provider, int $limit = 50, mixed $showcaseId = null): array
    {
        if ($showcaseId === null || trim((string) $showcaseId) === '') {
            return [
                'success' => false,
                'imported_count' => 0,
                'updated_count' => 0,
                'skipped_count' => 0,
                'error' => 'missing_showcase',
            ];
        }

        $targetShowcase = $this->resolveShowcaseForImport($provider, $showcaseId);
        if (!$targetShowcase instanceof ProductShowcase) {
            return [
                'success' => false,
                'imported_count' => 0,
                'updated_count' => 0,
                'skipped_count' => 0,
                'error' => 'invalid_showcase',
            ];
        }

        $userId = $this->resolveProviderUserId($provider);
        if ($userId === '') {
            $this->storeProviderState($provider, [
                'last_error_code' => 'missing_user_id',
                'last_error_message' => 'Configure o user id do Mercado Livre antes de importar produtos.',
            ]);

            return [
                'success' => false,
                'imported_count' => 0,
                'updated_count' => 0,
                'skipped_count' => 0,
                'error' => 'missing_user_id',
            ];
        }

        $this->refreshProviderAccessToken($provider);

        $itemIds = $this->listUserItemIds($userId, $provider, $limit);
        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $products = [];

        foreach ($itemIds as $itemId) {
            $itemId = trim((string) $itemId);
            if ($itemId === '') {
                continue;
            }

            $existing = $this->findProductByRemoteId($itemId);
            $item = $this->mercadoLivreClient->getItem($itemId, $provider);
            if (!is_array($item)) {
                $skipped++;
                continue;
            }

            $product = $this->importItemPayload($item, $provider, $targetShowcase);
            if (!$product instanceof Product) {
                $skipped++;
                continue;
            }

            $products[] = [
                'id' => $product->getId(),
                'remote_id' => $itemId,
                'name' => $product->getProduct(),
            ];

            $existing instanceof Product ? $updated++ : $imported++;
        }

        $this->storeProviderState($provider, [
            'last_sync_at' => date('Y-m-d H:i:s'),
            'last_product_import_count' => $imported + $updated,
            'last_product_import_skipped_count' => $skipped,
            'last_product_remote_count' => count($itemIds),
            'last_error_code' => null,
            'last_error_message' => null,
        ]);

        return [
            'success' => true,
            'imported_count' => $imported,
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'remote_count' => count($itemIds),
            'products' => $products,
        ];
    }

    /**
     * @return string[]
     */
    private function listUserItemIds(string $userId, People $provider, int $limit): array
    {
        $pageSize = max(1, min(100, $limit));
        $itemIds = [];
        $offset = 0;

        while (true) {
            $search = $this->mercadoLivreClient->searchUserItems(
                $userId,
                $provider,
                $offset,
                $pageSize
            );

            $pageIds = is_array($search['results'] ?? null) ? $search['results'] : [];
            if ($pageIds === []) {
                break;
            }

            foreach ($pageIds as $itemId) {
                $itemId = trim((string) $itemId);
                if ($itemId !== '') {
                    $itemIds[$itemId] = $itemId;
                }
            }

            $paging = is_array($search['paging'] ?? null) ? $search['paging'] : [];
            $total = (int) ($paging['total'] ?? 0);
            $offset += count($pageIds);

            if (($total > 0 && $offset >= $total) || count($pageIds) < $pageSize) {
                break;
            }
        }

        return array_values($itemIds);
    }

    private function handleQueuedProductImport(Integration $integration, array $payload): void
    {
        $provider = $integration->getPeople();
        if (!$provider instanceof People) {
            $provider = $this->resolveProviderFromPayload($payload);
        }

        if (!$provider instanceof People) {
            throw new \RuntimeException('Mercado Livre product import requires a provider.');
        }

        $result = $this->importProducts(
            $provider,
            (int) ($payload['limit'] ?? 50),
            $payload['showcase_id'] ?? null
        );

        if (empty($result['success']) && is_array($result)) {
            $this->storeProviderState($provider, [
                'last_error_code' => $result['error'] ?? 'product_import_failed',
                'last_error_message' => $this->formatProductImportError($result['error'] ?? null),
            ]);
        }
    }

    private function formatProductImportError(mixed $error): string
    {
        return match ((string) $error) {
            'missing_showcase' => 'Selecione a vitrine que recebera os produtos importados.',
            'invalid_showcase' => 'A vitrine selecionada nao pertence a empresa informada.',
            'missing_user_id' => 'Conecte a conta do Mercado Livre antes de importar produtos.',
            default => 'Nao foi possivel importar os produtos do Mercado Livre.',
        };
    }

    private function refreshProviderAccessToken(People $provider): bool
    {
        $refreshToken = $this->readConfigValue($provider, self::CONFIG_REFRESH_TOKEN);
        if ($refreshToken === '') {
            return false;
        }

        $clientId = $this->resolveClientId($provider);
        $clientSecret = $this->resolveClientSecret($provider);
        if ($clientId === '' || $clientSecret === '') {
            return false;
        }

        $token = $this->mercadoLivreClient->refreshAccessToken($clientId, $clientSecret, $refreshToken);
        if (!is_array($token)) {
            self::$logger?->error('Mercado Livre token refresh returned no payload', ['provider_id' => $provider->getId()]);
            $this->storeProviderState($provider, [
                'last_error_code' => 'token_refresh_failed',
                'last_error_message' => 'Nao foi possivel renovar a conexao com o Mercado Livre.',
            ]);

            return false;
        }

        $accessToken = trim((string) ($token['access_token'] ?? ''));
        if ($accessToken === '') {
            self::$logger?->error('Mercado Livre token refresh failed', [
                'provider_id' => $provider->getId(),
                'error' => $token['error'] ?? null,
                'status' => $token['status'] ?? null,
            ]);
            $this->storeProviderState($provider, [
                'last_error_code' => trim((string) ($token['error'] ?? 'token_refresh_failed')),
                'last_error_message' => $this->formatOAuthExchangeError($token)['message'],
            ]);

            return false;
        }

        $this->persistProviderConfig($provider, self::CONFIG_ACCESS_TOKEN, $accessToken);

        $nextRefreshToken = trim((string) ($token['refresh_token'] ?? ''));
        if ($nextRefreshToken !== '') {
            $this->persistProviderConfig($provider, self::CONFIG_REFRESH_TOKEN, $nextRefreshToken);
        }

        $userId = trim((string) ($token['user_id'] ?? $token['seller_id'] ?? ''));
        if ($userId !== '') {
            $this->persistProviderConfig($provider, self::CONFIG_USER_ID, $userId);
            $this->materializeProviderSellerId($provider, $userId);
        }

        $this->storeProviderState($provider, [
            'expires_in' => $token['expires_in'] ?? null,
            'last_error_code' => null,
            'last_error_message' => null,
            'token_refreshed_at' => date('Y-m-d H:i:s'),
        ]);

        return true;
    }

    public function handleWebhookCapture(Integration $integration): ?Order
    {
        $body = $this->decodeJson($integration->getBody());
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : $body;

        return $this->runAsProviderAdmin(
            $this->resolveProviderFromPayload($payload),
            fn (): ?Order => $this->doHandleWebhookCapture($integration)
        );
    }

    private function doHandleWebhookCapture(Integration $integration): ?Order
    {
        $body = $this->decodeJson($integration->getBody());
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : $body;
        $webhook = is_array($body['__webhook'] ?? null) ? $body['__webhook'] : [];
        $topic = strtolower(trim((string) ($payload['topic'] ?? $webhook['event_type'] ?? '')));
        $resource = trim((string) ($payload['resource'] ?? $webhook['resource'] ?? ''));

        if ($resource === '') {
            self::$logger?->warning('Mercado Livre webhook ignored without resource', [
                'integration_id' => $integration->getId(),
                'topic' => $topic,
            ]);

            return null;
        }

        // Topics beyond items/orders/shipments (api-platform-integration#436): items_prices, payments, questions, messages, claims,
        // promotions, Full, catalog competition, flex... are handled by the reactor, which records the outcome on this integration row.
        $note = MercadoLivreNotifications::parse($payload, $webhook);
        if ($this->notificationReactor !== null && $this->isReactorTopic($note['topic'])) {
            return $this->reactToNotification($integration, $note, $payload, $webhook);
        }

        if (str_contains($topic, 'item') || str_starts_with($resource, '/items/')) {
            $provider = $this->resolveProviderFromPayload($payload);
            $itemId = $this->extractResourceId($resource);
            $item = $this->mercadoLivreClient->getItem($itemId, $provider);
            if (!is_array($item)) {
                return null;
            }

            $provider ??= $this->resolveProviderFromSellerId($item['seller_id'] ?? null);
            if (!$provider instanceof People) {
                self::$logger?->warning('Mercado Livre item webhook ignored because seller was not configured', [
                    'integration_id' => $integration->getId(),
                    'item_id' => $itemId,
                    'seller_id' => $item['seller_id'] ?? null,
                ]);

                return null;
            }

            $this->importItemPayload($item, $provider);
            $this->storeWebhookState($provider, $webhook, $payload, [
                'last_webhook_product_id' => $itemId,
            ]);
            $this->recordNotificationReaction($integration, 'Cópia local do anúncio ' . $itemId . ' atualizada', $note);

            return null;
        }

        if (str_contains($topic, 'order') || str_starts_with($resource, '/orders/')) {
            $provider = $this->resolveProviderFromPayload($payload);
            $orderId = $this->extractResourceId($resource);
            $orderPayload = $this->mercadoLivreClient->getOrder($orderId, $provider);
            if (!is_array($orderPayload)) {
                return null;
            }

            $provider ??= $this->resolveProviderFromSellerId($orderPayload['seller']['id'] ?? $orderPayload['seller_id'] ?? null);
            if (!$provider instanceof People) {
                self::$logger?->warning('Mercado Livre order webhook ignored because seller was not configured', [
                    'integration_id' => $integration->getId(),
                    'order_id' => $orderId,
                    'seller_id' => $orderPayload['seller']['id'] ?? $orderPayload['seller_id'] ?? null,
                ]);

                return null;
            }

            $order = $this->importOrderPayload($orderPayload, $provider);
            $this->storeWebhookState($provider, $webhook, $payload, [
                'last_webhook_order_id' => $orderId,
                'last_imported_order_id' => $order?->getId(),
            ]);
            $this->recordNotificationReaction($integration, 'Pedido ' . $orderId . ' importado/atualizado', $note);

            return $order;
        }

        if (str_starts_with($topic, 'shipments') || str_starts_with($resource, '/shipments/')) {
            $provider = $this->resolveProviderFromPayload($payload);
            $order = $this->syncShipmentById($this->extractResourceId($resource), $provider);
            if ($provider instanceof People) {
                $this->storeWebhookState($provider, $webhook, $payload, [
                    'last_webhook_shipment_id' => $this->extractResourceId($resource),
                ]);
            }
            $this->recordNotificationReaction($integration, 'Envio ' . $this->extractResourceId($resource) . ' atualizado', $note);
            // The label of a shipment ready to print goes to the local cache; one that left is dropped.
            $cacheProvider = $provider ?? $order?->getProvider();
            if ($order instanceof Order && $cacheProvider instanceof People && $this->labelCache !== null) {
                try {
                    $this->labelCache->onShipmentChanged($cacheProvider, $order, self::readOrderShipment($order));
                } catch (\Throwable $exception) {
                    self::$logger?->warning('Mercado Livre label cache failed on webhook', [
                        'order_id' => $order->getId(),
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            return $order;
        }

        self::$logger?->info('Mercado Livre webhook archived without importer', [
            'integration_id' => $integration->getId(),
            'topic' => $topic,
            'resource' => $resource,
        ]);

        return null;
    }

    /** Topics the reactor handles: every known topic except the three that already had their own branch. */
    private function isReactorTopic(string $topic): bool
    {
        return MercadoLivreNotifications::definition($topic) !== null
            && !in_array($topic, ['orders_v2', 'items', 'shipments'], true);
    }

    /**
     * @param array<string, mixed> $note MercadoLivreNotifications::parse()
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $webhook
     */
    private function reactToNotification(Integration $integration, array $note, array $payload, array $webhook): ?Order
    {
        $provider = $this->resolveProviderFromPayload($payload);
        $sync = [
            'item' => function (string $itemId) use ($provider): bool {
                $item = $this->mercadoLivreClient->getItem($itemId, $provider);
                if (!is_array($item)) {
                    return false;
                }
                $owner = $provider ?? $this->resolveProviderFromSellerId($item['seller_id'] ?? null);

                if (!$owner instanceof People) {
                    return false;
                }
                $this->importItemPayload($item, $owner);

                return true;
            },
            'order' => function (string $orderId) use ($provider): bool {
                $payload = $this->mercadoLivreClient->getOrder($orderId, $provider);
                if (!is_array($payload)) {
                    return false;
                }
                $owner = $provider ?? $this->resolveProviderFromSellerId($payload['seller']['id'] ?? $payload['seller_id'] ?? null);
                if (!$owner instanceof People) {
                    return false;
                }
                $this->importOrderPayload($payload, $owner);

                return true;
            },
            'payment_order' => function (string $paymentId) use ($provider): bool {
                $payment = $this->mercadoLivreClient->requestApi('GET', '/collections/' . $paymentId, [], $provider);
                if (!is_array($payment)) {
                    return false;
                }
                $orderId = (string) ($payment['collection']['order_id'] ?? $payment['order_id'] ?? '');
                $owner = $provider;
                if (preg_match('/^\d+$/', $orderId) !== 1 || !$owner instanceof People) {
                    return true;
                }
                $orderPayload = $this->mercadoLivreClient->getOrder($orderId, $owner);
                if (!is_array($orderPayload)) {
                    return false;
                }
                $this->importOrderPayload($orderPayload, $owner);

                return true;
            },
            'shipment' => function (string $shipmentId) use ($provider): bool {
                $this->syncShipmentById($shipmentId, $provider);

                return true;
            },
        ];
        $reaction = $this->notificationReactor->react($provider, $note, $sync);
        $this->storeReaction($integration, $reaction);
        if ($provider instanceof People) {
            $this->storeWebhookState($provider, $webhook, $payload, []);
        }
        if (!empty($reaction['retryable'])) {
            // The worker retries (Messenger); when the retries end the row stays in "error" and mercadolivre_retry_notification re-queues it.
            throw new \RuntimeException((string) $reaction['summary']);
        }

        return null;
    }

    /** @param array<string, mixed> $note */
    private function recordNotificationReaction(Integration $integration, string $summary, array $note): void
    {
        $this->storeReaction($integration, [
            'status' => 'done',
            'handling' => MercadoLivreNotifications::SYNC,
            'attention' => false,
            'summary' => $summary,
            'ref' => MercadoLivreNotifications::resourceRef((string) $note['topic'], (string) $note['resource']),
            'tool' => MercadoLivreNotifications::definition((string) $note['topic'])['tool'] ?? null,
            'at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** The outcome stays on the integration row (headers.webhook.reaction); never fails the processing. @param array<string, mixed> $reaction */
    private function storeReaction(Integration $integration, array $reaction): void
    {
        try {
            $headers = json_decode((string) $integration->getHeaders(), true);
            $headers = is_array($headers) ? $headers : [];
            $headers['webhook'] = is_array($headers['webhook'] ?? null) ? $headers['webhook'] : [];
            $headers['webhook']['reaction'] = $reaction;
            $integration->setHeaders((string) json_encode($headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            $this->entityManager->persist($integration);
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            self::$logger?->warning('Mercado Livre notification reaction not stored', ['integration_id' => $integration->getId(), 'error' => $exception->getMessage()]);
        }
    }

    /** Application (client) id of the Mercado Livre app: what GET /missed_feeds?app_id= needs. */
    public function getApplicationId(People $provider): string
    {
        return $this->resolveClientId($provider);
    }

    public function canHandleWebhookPayload(array $payload): bool
    {
        return $this->resolveProviderFromPayload($payload) instanceof People;
    }

    public function importItemPayload(array $item, People $provider, ?ProductShowcase $targetShowcase = null): ?Product
    {
        $remoteId = trim((string) ($item['id'] ?? ''));
        if ($remoteId === '') {
            return null;
        }

        $title = trim((string) ($item['title'] ?? $remoteId));
        $productName = $title !== '' ? $this->limitText($title, 255) : $remoteId;
        $price = (float) ($item['price'] ?? 0);
        $status = strtolower(trim((string) ($item['status'] ?? '')));
        $permalink = trim((string) ($item['permalink'] ?? ''));
        $description = $this->resolveItemDescription($remoteId, $provider);
        $productDescription = $description !== '' ? $description : 'Produto importado do Mercado Livre.';

        $product = $this->findProductByRemoteId($remoteId);
        if (!$product instanceof Product) {
            $product = new Product();
            $product->setCompany($provider);
            $product->setProduct($productName);
            $product->setDescription($productDescription);
            $product->setPrice($price);
            $product->setSku($this->buildSku($remoteId));
            $product->setType('product');
            $product->setProductCondition('new');
            $product->setActive(!in_array($status, ['closed', 'inactive', 'under_review'], true));
            $product->setProductUnit($this->discoverProductUnity());
            $this->entityManager->persist($product);
        }

        $category = $this->resolveMercadoLivreCategory($provider, $item);

        $product->setProduct($productName);
        $product->setDescription($productDescription);
        $product->setPrice($price);
        // A duplicate merged into another product (#206) stays inactive; its listing sells through the main one.
        $product->setActive(!in_array($status, ['closed', 'inactive', 'under_review'], true) && !$this->isMergedProduct($product));

        $this->linkProductCategory($product, $category);
        $this->unlinkGenericMercadoLivreCategory($product, $provider, $category);
        $this->entityManager->flush();

        $sellerId = trim((string) ($item['seller_id'] ?? ''));
        if ($sellerId !== '') {
            $this->materializeProviderSellerId($provider, $sellerId);
        }

        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'id', $remoteId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'code', $remoteId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'permalink', $permalink, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'seller_id', $sellerId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'category_id', $item['category_id'] ?? '', 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'listing_type_id', $item['listing_type_id'] ?? '', 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', (int) $product->getId(), 'catalog_product_id', $item['catalog_product_id'] ?? '', 'text', 'mercadolivre');
        // Full (fulfillment) listing marks, api-platform-integration#381: the picking leaves Full products out.
        // Written even when empty, so a listing that left Full clears the old value.
        $this->syncProductListingMark((int) $product->getId(), 'logistic_type', (string) ($item['shipping']['logistic_type'] ?? ''));
        $this->syncProductListingMark((int) $product->getId(), 'inventory_id', (string) ($item['inventory_id'] ?? ''));
        // GTIN of the listing (and of each variation when the payload carries it) feeds the picking scan (#274).
        $this->productBarcodes?->syncMercadoLivreItem((int) $product->getId(), $item);

        $settings = [
            'source' => 'mercadolivre',
            'remote_id' => $remoteId,
            'status' => $status,
            'sub_status' => is_array($item['sub_status'] ?? null) ? array_values($item['sub_status']) : null,
            'tags' => is_array($item['tags'] ?? null) ? array_values($item['tags']) : null,
            'health' => $item['health'] ?? null,
            'currency_id' => $item['currency_id'] ?? null,
            'base_price' => $item['base_price'] ?? null,
            'original_price' => $item['original_price'] ?? null,
            'available_quantity' => $item['available_quantity'] ?? null,
            'sold_quantity' => $item['sold_quantity'] ?? null,
            'thumbnail' => $item['thumbnail'] ?? null,
            'secure_thumbnail' => $item['secure_thumbnail'] ?? null,
            'permalink' => $permalink !== '' ? $permalink : null,
            'category_id' => $item['category_id'] ?? null,
            'category_name' => $category->getName(),
            'condition' => $item['condition'] ?? null,
            'listing_type_id' => $item['listing_type_id'] ?? null,
            'buying_mode' => $item['buying_mode'] ?? null,
            'catalog_product_id' => $item['catalog_product_id'] ?? null,
            'seller_id' => $sellerId !== '' ? $sellerId : null,
            'seller_custom_field' => $item['seller_custom_field'] ?? null,
            'date_created' => $item['date_created'] ?? null,
            'last_updated' => $item['last_updated'] ?? null,
            'start_time' => $item['start_time'] ?? null,
            'stop_time' => $item['stop_time'] ?? null,
            'official_store_id' => $item['official_store_id'] ?? null,
            'accepts_mercadopago' => $item['accepts_mercadopago'] ?? null,
            'shipping' => is_array($item['shipping'] ?? null) ? $item['shipping'] : null,
            'attributes' => $this->normalizeMercadoLivreAttributes($item['attributes'] ?? []),
            'sale_terms' => $this->normalizeMercadoLivreAttributes($item['sale_terms'] ?? []),
            'pictures' => $this->normalizeMercadoLivrePictures($item['pictures'] ?? []),
        ];

        $this->syncProductPictures($product, $provider, $item['pictures'] ?? []);

        if ($targetShowcase instanceof ProductShowcase) {
            $this->upsertShowcaseItem($targetShowcase, $product, $remoteId, $price, $settings, $product->isActive());
        }

        $this->entityManager->flush();

        return $product;
    }

    /**
     * Creates or refreshes the ERP order of a Mercado Livre order payload (idempotent).
     *
     * An existing order is written through the entity only when something relevant changed: status, total, the
     * remote state (status, tags, pack) or the shipment summary, sync timestamps ignored. Otherwise only the sync
     * timestamps are stored, with plain SQL that keeps alter_date and fires no order listener (websocket,
     * production queue, settlement), so the periodic reconciliation does not rewrite unchanged orders
     * (api-platform-integration#220).
     */
    public function importOrderPayload(array $payload, People $provider): ?Order
    {
        $remoteId = trim((string) ($payload['id'] ?? $payload['order_id'] ?? ''));
        if ($remoteId === '') {
            return null;
        }

        $remoteStatus = trim((string) ($payload['status'] ?? 'pending'));
        $tags = is_array($payload['tags'] ?? null) ? array_values(array_map('strval', $payload['tags'])) : [];
        $order = $this->findOrderByRemoteId($remoteId);
        if ($order instanceof Order && $order->getId()) {
            return $this->refreshOrderPayload($order, $payload, $provider, $remoteId, $remoteStatus, $tags);
        }

        // Resolved before persisting a new order: creating a missing status flushes, and the order needs one.
        $status = $this->resolveOrderStatus($remoteStatus, [], $tags);
        $order = new Order();
        $order->setStatus($status);
        $order->setProvider($provider);
        $order->setClient($this->resolveBuyer($payload));
        $order->setPayer($order->getClient());
        $this->linkBuyer($provider, $order->getClient());
        $order->setApp(Order::APP_MERCADO_LIVRE);
        $order->setOrderType(Order::ORDER_TYPE_SALE);
        $order->setExternalCode($remoteId);
        $order->setOrderDate($this->parseDate($payload['date_created'] ?? null) ?? new \DateTime());
        $this->entityManager->persist($order);

        $order->setPrice(self::orderTotal($payload));
        $order->setAlterDate(new \DateTime());
        $order->setComments('Mercado Livre #' . $remoteId);
        $order->addOtherInformations(self::APP_CONTEXT, self::orderRemoteState($payload, $remoteId, $tags) + [
            'last_synced_at' => date('Y-m-d H:i:s'),
        ]);

        $this->entityManager->flush();

        $this->storeOrderExtraData($order, $payload, $remoteId);

        if ($order->getOrderProducts()->count() === 0) {
            $variations = $this->addOrderProducts($order, $payload['order_items'] ?? []);
            $this->entityManager->flush();
            $this->storeOrderProductVariations($variations);
        }

        $shipmentId = self::payloadShipmentId($payload);
        if ($shipmentId !== '') {
            $summary = $this->syncOrderShipment($order, $shipmentId, $provider);
            if (is_array($summary)) {
                $order->setStatus($this->resolveOrderStatus($remoteStatus, $summary, $tags));
            }
        }

        $this->entityManager->flush();

        // Sale takes the stock out of the warehouse of its logistic type (Full or own), once (#175).
        $this->stockService?->applyOrderStock($order, self::readOrderShipment($order));

        // Automatic sale NF-e when the shipment waits for it (#148). Off unless enabled for the company; never throws.
        $this->invoiceService?->onOrderSynced($order, $provider);

        return $order;
    }

    private function refreshOrderPayload(Order $order, array $payload, People $provider, string $remoteId, string $remoteStatus, array $tags): Order
    {
        $shipmentId = self::payloadShipmentId($payload);
        $currentShipment = self::readOrderShipment($order);
        $shipment = $shipmentId !== '' ? $this->fetchOrderShipmentSummary($order, $shipmentId, $provider) : null;
        $status = $this->resolveOrderStatus($remoteStatus, is_array($shipment) ? $shipment : $currentShipment, $tags);
        $total = self::orderTotal($payload);
        $comments = 'Mercado Livre #' . $remoteId;
        $state = self::orderRemoteState($payload, $remoteId, $tags);
        $now = date('Y-m-d H:i:s');

        $changed = $order->getStatus()?->getId() !== $status->getId()
            || abs((float) $order->getPrice() - $total) > 0.004
            || $order->getComments() !== $comments
            || self::syncedOnly($this->readOrderRemoteState($order), 'last_synced_at') != $state
            || (is_array($shipment) && self::syncedOnly($currentShipment, 'synced_at') != self::syncedOnly($shipment, 'synced_at'));
        $needsItems = $order->getOrderProducts()->count() === 0;

        if ($changed || $needsItems) {
            $order->setStatus($status);
            $order->setPrice($total);
            $order->setAlterDate(new \DateTime());
            $order->setComments($comments);
            $order->addOtherInformations(self::APP_CONTEXT, $state + ['last_synced_at' => $now]);
            if (is_array($shipment)) {
                $order->addOtherInformations(MercadoLivreShipmentSummary::ORDER_KEY, $shipment);
            }
            $this->entityManager->flush();
            $this->storeOrderExtraData($order, $payload, $remoteId);

            if ($needsItems) {
                $variations = $this->addOrderProducts($order, $payload['order_items'] ?? []);
                $this->entityManager->flush();
                $this->storeOrderProductVariations($variations);
            }
        } else {
            // The shipment timestamp moves only when Mercado Livre answered (fromRemote keeps the old one otherwise).
            $shipmentFetched = is_array($shipment) && ($shipment['synced_at'] ?? null) !== ($currentShipment['synced_at'] ?? null);
            $this->touchOrderSync($order, $now, $shipmentFetched);
        }

        // Sale takes the stock out of the warehouse of its logistic type (Full or own), once (#175).
        $this->stockService?->applyOrderStock($order, self::readOrderShipment($order));

        // Automatic sale NF-e when the shipment waits for it (#148). Off unless enabled for the company; never throws.
        $this->invoiceService?->onOrderSynced($order, $provider);

        return $order;
    }

    /**
     * Stores the sync timestamps of an unchanged order. Plain SQL: keeps alter_date and fires no order listener.
     * JSON_SET only replaces keys that already exist under the Mercado Livre objects.
     */
    private function touchOrderSync(Order $order, string $now, bool $shipment): void
    {
        $paths = "'$." . self::APP_CONTEXT . ".last_synced_at', :now";
        if ($shipment) {
            $paths .= ", '$." . MercadoLivreShipmentSummary::ORDER_KEY . ".synced_at', :now";
        }

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE orders SET other_informations = JSON_SET(other_informations, {$paths}), alter_date = alter_date
              WHERE id = :id AND other_informations IS NOT NULL AND JSON_VALID(other_informations)",
            ['now' => $now, 'id' => $order->getId()]
        );
    }

    private function storeOrderExtraData(Order $order, array $payload, string $remoteId): void
    {
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'id', $remoteId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'code', $remoteId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'pack_id', $payload['pack_id'] ?? '', 'text', 'mercadolivre');
    }

    private static function orderTotal(array $payload): float
    {
        return (float) ($payload['total_amount'] ?? $payload['paid_amount'] ?? 0);
    }

    private static function payloadShipmentId(array $payload): string
    {
        return trim((string) (is_array($payload['shipping'] ?? null) ? ($payload['shipping']['id'] ?? '') : ''));
    }

    /** Remote state kept on the order, without the sync timestamp. */
    public static function orderRemoteState(array $payload, string $remoteId, array $tags): array
    {
        return [
            'id' => $remoteId,
            'pack_id' => $payload['pack_id'] ?? null,
            'status' => $payload['status'] ?? null,
            'tags' => $tags,
            'date_created' => $payload['date_created'] ?? null,
        ];
    }

    /** $data without the sync timestamp $key, for comparing what Mercado Livre reports. */
    public static function syncedOnly(array $data, string $key): array
    {
        unset($data[$key]);

        return $data;
    }

    /**
     * Shipments webhook: refreshes the shipment and the status of the order it belongs to, importing the order
     * when it is not in the ERP yet.
     */
    public function syncShipmentById(string $shipmentId, ?People $provider): ?Order
    {
        $shipmentId = trim($shipmentId);
        if ($shipmentId === '') {
            return null;
        }

        $order = $this->findOrderByShipmentId($shipmentId);
        if ($order instanceof Order) {
            $provider ??= $order->getProvider();
            $orderId = trim((string) ($this->readOrderRemoteState($order)['id'] ?? $order->getExternalCode() ?? ''));
            if ($orderId !== '' && $provider instanceof People) {
                $payload = $this->mercadoLivreClient->getOrder($orderId, $provider);
                if (is_array($payload)) {
                    return $this->importOrderPayload($payload, $provider);
                }
            }

            return null;
        }

        if (!$provider instanceof People) {
            return null;
        }

        $shipment = $this->mercadoLivreClient->getShipment($shipmentId, $provider);
        $orderId = trim((string) ($shipment['order_id'] ?? ''));
        if ($orderId === '') {
            return null;
        }

        $payload = $this->mercadoLivreClient->getOrder($orderId, $provider);

        return is_array($payload) ? $this->importOrderPayload($payload, $provider) : null;
    }

    private function readOrderRemoteState(Order $order): array
    {
        $info = $order->getOtherInformations(true);
        $key = self::APP_CONTEXT;
        $value = is_object($info) && isset($info->$key) ? $info->$key : null;

        return (is_array($value) || is_object($value)) ? (json_decode(json_encode($value), true) ?: []) : [];
    }

    /**
     * Periodic reconciliation (maintenance routine and console): imports and refreshes the orders created in the
     * last $days days, then refreshes up to $openLimit older ERP orders that are still not final, oldest sync
     * first, so status changes missed by the webhook still reach the ERP.
     *
     * @return array{success: bool, imported: int, updated: int, failed: int, refreshed_open: int, total: ?int}
     */
    public function reconcileOrders(People $provider, int $days = 3, int $openLimit = 40, int $maxPages = 20): array
    {
        return $this->runAsProviderAdmin($provider, fn (): array => $this->doReconcileOrders($provider, $days, $openLimit, $maxPages));
    }

    private function doReconcileOrders(People $provider, int $days, int $openLimit, int $maxPages): array
    {
        $imported = 0;
        $updated = 0;
        $failed = 0;
        $total = null;
        $seen = [];

        for ($page = 0, $offset = 0; $page < $maxPages; $page++, $offset += 50) {
            $result = $this->importRecentOrders($provider, 50, null, $offset, $days);
            if (empty($result['orders']) && !empty($result['error'])) {
                $failed++;
                break;
            }
            $imported += (int) ($result['imported'] ?? 0);
            $updated += (int) ($result['updated'] ?? 0);
            $failed += (int) ($result['failed'] ?? 0);
            foreach ($result['orders'] ?? [] as $row) {
                $seen[(string) ($row['remote_id'] ?? '')] = true;
            }
            $total = isset($result['paging']['total']) ? (int) $result['paging']['total'] : null;
            if ($total === null || $offset + 50 >= $total) {
                break;
            }
        }

        $refreshed = 0;
        if ($openLimit > 0) {
            // Oldest sync first. An unchanged order keeps its alter_date (#220), so the rotation follows the sync
            // timestamp kept in other_informations.
            $openIds = array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
                "SELECT o.id FROM orders o JOIN status s ON s.id = o.status_id
                  WHERE o.provider_id = :provider AND o.app = :app
                    AND (s.real_status IN ('open', 'pending') OR s.status IN (" . MercadoLivreOrderStatus::inProgressSql() . "))
                    AND o.order_date >= :since
                  ORDER BY COALESCE(JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$." . self::APP_CONTEXT . ".last_synced_at')), '') ASC, o.id ASC
                  LIMIT " . max(1, $openLimit + count($seen)),
                [
                    'provider' => $provider->getId(),
                    'app' => Order::APP_MERCADO_LIVRE,
                    'since' => (new \DateTimeImmutable('-60 days'))->format('Y-m-d H:i:s'),
                ]
            ));
            $byId = [];
            foreach ($openIds === [] ? [] : $this->entityManager->getRepository(Order::class)->findBy(['id' => $openIds]) as $found) {
                $byId[(int) $found->getId()] = $found;
            }
            $openOrders = array_values(array_filter(array_map(static fn (int $id) => $byId[$id] ?? null, $openIds)));

            foreach ($openOrders as $order) {
                if ($refreshed >= $openLimit) {
                    break;
                }
                $remoteId = trim((string) ($this->readOrderRemoteState($order)['id'] ?? $order->getExternalCode() ?? ''));
                if ($remoteId === '' || isset($seen[$remoteId])) {
                    continue;
                }
                $payload = $this->mercadoLivreClient->getOrder($remoteId, $provider);
                if (!is_array($payload)) {
                    $failed++;
                    continue;
                }
                try {
                    $this->importOrderPayload($payload, $provider);
                    $refreshed++;
                } catch (\Throwable $exception) {
                    $failed++;
                    self::$logger?->error('Mercado Livre order reconcile failed', [
                        'order_id' => $remoteId,
                        'exception' => $exception->getMessage(),
                    ]);
                }
            }
        }

        $this->storeProviderState($provider, [
            'last_orders_reconcile_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'success' => $failed === 0,
            'imported' => $imported,
            'updated' => $updated,
            'failed' => $failed,
            'refreshed_open' => $refreshed,
            'total' => $total,
        ];
    }

    /** @return list<People> companies of the current tenant connected to Mercado Livre */
    public function listConnectedProviders(): array
    {
        $configs = $this->entityManager->getRepository(Config::class)->findBy(['configKey' => self::CONFIG_USER_ID]);
        $providers = [];
        foreach ($configs as $config) {
            $people = $config instanceof Config ? $config->getPeople() : null;
            if ($people instanceof People && $this->readConfigValue($people, self::CONFIG_ACCESS_TOKEN) !== '') {
                $providers[(int) $people->getId()] = $people;
            }
        }

        return array_values($providers);
    }

    /**
     * Stores the Mercado Livre shipment summary on the order, so the conference display can list the day's
     * labels and resolve a scanned label back to its order. Keeps the local print mark across refreshes.
     */
    public function syncOrderShipment(Order $order, string $shipmentId, People $provider): ?array
    {
        $shipmentId = trim($shipmentId);
        if ($shipmentId === '') {
            return null;
        }

        $summary = $this->fetchOrderShipmentSummary($order, $shipmentId, $provider);
        $order->addOtherInformations(MercadoLivreShipmentSummary::ORDER_KEY, $summary);

        return $summary;
    }

    /** Shipment summary from Mercado Livre, with its extra data stored, without writing it on the order. */
    private function fetchOrderShipmentSummary(Order $order, string $shipmentId, People $provider): array
    {
        $remote = $this->mercadoLivreClient->getShipment($shipmentId, $provider);
        $current = self::readOrderShipment($order);
        $summary = MercadoLivreShipmentSummary::fromRemote($shipmentId, is_array($remote) ? $remote : null, $current);

        if (empty($summary['invoice_key']) && MercadoLivreShipmentSummary::isPrintable($summary)) {
            $summary['invoice_key'] = $this->fetchShipmentInvoiceKey($shipmentId, $provider);
        }

        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'shipment_id', $shipmentId, 'text', 'mercadolivre');
        if (!empty($summary['invoice_key'])) {
            $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'invoice_key', (string) $summary['invoice_key'], 'text', 'mercadolivre');
        }

        return $summary;
    }

    public function storeOrderShipment(Order $order, array $summary): void
    {
        $order->addOtherInformations(MercadoLivreShipmentSummary::ORDER_KEY, $summary);
    }

    public function findOrderByShipmentId(string $shipmentId): ?Order
    {
        $order = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'shipment_id', trim($shipmentId), Order::class);

        return $order instanceof Order ? $order : null;
    }

    /**
     * Every order shipped in the same parcel as $order: a Mercado Livre cart (pack) with several orders
     * has one shipment and one label. Matched by the shipment id and by the pack id; always includes
     * $order itself, ordered by id.
     *
     * @return list<Order>
     */
    public function findShipmentOrders(Order $order): array
    {
        $ids = [(int) $order->getId()];
        $shipmentId = trim((string) (self::readOrderShipment($order)['id'] ?? ''));
        if ($shipmentId !== '') {
            $ids = array_merge($ids, $this->findEntityIdsByExtraData('shipment_id', $shipmentId, 'Order'));
        }
        $packId = trim((string) ($this->extraDataService->getExtraDataValue(self::APP_CONTEXT, 'Order', (int) $order->getId(), 'pack_id') ?? ''));
        if ($packId !== '' && $packId !== '0') {
            $ids = array_merge($ids, $this->findEntityIdsByExtraData('pack_id', $packId, 'Order'));
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (count($ids) === 1) {
            return [$order];
        }

        $providerId = $order->getProvider()?->getId();
        $orders = $this->entityManager->getRepository(Order::class)->findBy(['id' => $ids], ['id' => 'ASC']);

        return array_values(array_filter(
            $orders,
            static fn (mixed $candidate): bool => $candidate instanceof Order && $candidate->getProvider()?->getId() === $providerId
        )) ?: [$order];
    }

    /** @return list<int> */
    private function findEntityIdsByExtraData(string $fieldName, string $value, string $entityName): array
    {
        $extraFields = $this->extraDataService->discoveryExtraFields($fieldName, self::APP_CONTEXT, '{}');
        if (!$extraFields instanceof ExtraFields || (int) $extraFields->getId() <= 0) {
            return [];
        }

        $rows = $this->entityManager->getRepository(ExtraData::class)->createQueryBuilder('ed')
            ->select('ed.entity_id')
            ->andWhere('ed.extra_fields = :extraFields')
            ->andWhere('ed.entity_name = :entityName')
            ->andWhere('ed.value = :value')
            ->setParameter('extraFields', $extraFields)
            ->setParameter('entityName', $entityName)
            ->setParameter('value', $value)
            ->setMaxResults(20)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_filter(array_map('intval', $rows)));
    }

    public function findOrderByInvoiceKey(string $invoiceKey): ?Order
    {
        $order = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'invoice_key', trim($invoiceKey), Order::class);

        return $order instanceof Order ? $order : null;
    }

    /** NF-e access key of the sale invoice the Mercado Livre invoicer issued for the shipment, when there is one. */
    private function fetchShipmentInvoiceKey(string $shipmentId, People $provider): ?string
    {
        $userId = $this->resolveProviderUserId($provider);
        if ($userId === '') {
            return null;
        }

        $invoice = $this->mercadoLivreClient->requestApi(
            'GET',
            '/users/' . rawurlencode($userId) . '/invoices/shipments/' . rawurlencode($shipmentId),
            [],
            $provider
        );
        $key = preg_replace('/\D+/', '', (string) ($invoice['attributes']['invoice_key'] ?? '')) ?? '';

        return strlen($key) === 44 ? $key : null;
    }

    public static function readOrderShipment(Order $order): array
    {
        $info = $order->getOtherInformations(true);
        $key = MercadoLivreShipmentSummary::ORDER_KEY;
        $value = is_object($info) && isset($info->$key) ? $info->$key : null;

        return (is_array($value) || is_object($value)) ? (json_decode(json_encode($value), true) ?: []) : [];
    }

    /**
     * Sold variation (color, size...) of each order item, kept in the extra data ("particulars") of the
     * order product so the conference display can show what to pack.
     *
     * @param list<array{order_product: OrderProduct, variation_id: string, variation: string}> $variations
     */
    private function storeOrderProductVariations(array $variations): void
    {
        foreach ($variations as $variation) {
            $orderProductId = (int) $variation['order_product']->getId();
            if ($orderProductId <= 0) {
                continue;
            }
            if ($variation['variation_id'] !== '') {
                $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'OrderProduct', $orderProductId, 'variation_id', $variation['variation_id'], 'text', 'mercadolivre');
            }
            if ($variation['variation'] !== '') {
                $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'OrderProduct', $orderProductId, 'variation', $variation['variation'], 'text', 'mercadolivre');
            }
        }
    }

    public function getOrderProductVariation(OrderProduct $orderProduct): string
    {
        return (string) ($this->extraDataService->getExtraDataValue(self::APP_CONTEXT, 'OrderProduct', (int) $orderProduct->getId(), 'variation') ?? '');
    }

    /** Mercado Livre variation id of the order item ('' for listings without variations). */
    public function getOrderProductVariationId(OrderProduct $orderProduct): string
    {
        return (string) ($this->extraDataService->getExtraDataValue(self::APP_CONTEXT, 'OrderProduct', (int) $orderProduct->getId(), 'variation_id') ?? '');
    }

    /** "Cor: Preto · Tamanho: M" from the order item's variation_attributes. */
    public static function describeVariation(mixed $attributes): string
    {
        if (!is_array($attributes)) {
            return '';
        }

        $parts = [];
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $name = trim((string) ($attribute['name'] ?? $attribute['id'] ?? ''));
            $value = trim((string) ($attribute['value_name'] ?? $attribute['value_id'] ?? ''));
            if ($value !== '') {
                $parts[] = $name !== '' ? $name . ': ' . $value : $value;
            }
        }

        return implode(' · ', $parts);
    }

    /** @return list<array{order_product: OrderProduct, variation_id: string, variation: string}> */
    private function addOrderProducts(Order $order, mixed $items): array
    {
        $variations = [];
        if (!is_array($items)) {
            return $variations;
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemProduct = is_array($item['item'] ?? null) ? $item['item'] : [];
            $remoteItemId = trim((string) ($itemProduct['id'] ?? ''));
            $product = $remoteItemId !== '' ? $this->findProductByRemoteId($remoteItemId) : null;

            if (!$product instanceof Product && $remoteItemId !== '') {
                $remoteItem = $this->mercadoLivreClient->getItem($remoteItemId, $order->getProvider());
                if (is_array($remoteItem)) {
                    $product = $this->importItemPayload($remoteItem, $order->getProvider());
                }
            }

            if (!$product instanceof Product) {
                continue;
            }
            $product = $this->canonicalProduct($product);

            $quantity = (float) ($item['quantity'] ?? 1);
            $unitPrice = (float) ($item['unit_price'] ?? $item['full_unit_price'] ?? $product->getPrice());

            $orderProduct = new OrderProduct();
            $orderProduct->setOrder($order);
            $orderProduct->setProduct($product);
            $orderProduct->setProductShowcaseItem($this->findShowcaseItemByRemoteCode($remoteItemId, $order->getProvider()));
            $orderProduct->setStatus($this->statusService->discoveryStatus('open', 'open', 'order_product'));
            $orderProduct->setQuantity($quantity);
            $orderProduct->setPrice($unitPrice);
            $orderProduct->setTotal($quantity * $unitPrice);
            $orderProduct->setOutInventory($product->getDefaultOutInventory());
            $order->addOrderProduct($orderProduct);
            $this->entityManager->persist($orderProduct);

            $variationId = trim((string) ($itemProduct['variation_id'] ?? ''));
            $variation = self::describeVariation($itemProduct['variation_attributes'] ?? []);
            if ($variationId !== '' || $variation !== '') {
                $variations[] = ['order_product' => $orderProduct, 'variation_id' => $variationId, 'variation' => $variation];
            }
        }

        return $variations;
    }

    /**
     * One person per buyer (#361): by document or e-mail, then by the buyer id of Mercado Livre, which the person
     * keeps from then on. Orders usually come without document and e-mail.
     */
    private function resolveBuyer(array $payload): People
    {
        $buyerId = trim((string) (is_array($payload['buyer'] ?? null) ? ($payload['buyer']['id'] ?? '') : ''));
        if ($buyerId === '' || $buyerId === '0' || $this->buyerRegistry === null) {
            return $this->discoverBuyer($payload, '');
        }

        return $this->buyerRegistry->exclusively($buyerId, function () use ($payload, $buyerId): People {
            $person = $this->discoverBuyer($payload, $buyerId);
            $this->buyerRegistry->remember((int) $person->getId(), $buyerId);

            return $person;
        });
    }

    private function discoverBuyer(array $payload, string $buyerId): People
    {
        $buyer = is_array($payload['buyer'] ?? null) ? $payload['buyer'] : [];
        $document = preg_replace('/\D+/', '', (string) ($buyer['billing_info']['doc_number'] ?? ''));
        $email = trim((string) ($buyer['email'] ?? ''));
        $nickname = trim((string) ($buyer['nickname'] ?? ''));
        $name = trim((string) (($buyer['first_name'] ?? '') . ' ' . ($buyer['last_name'] ?? '')));
        $name = $name !== '' ? $name : ($nickname !== '' ? $nickname : 'Cliente Mercado Livre');

        $known = $buyerId !== ''
            && !($document !== '' && $this->peopleService->getDocument($document)?->getPeople())
            && !($email !== '' && $this->peopleService->getEmail($email)?->getPeople())
            ? $this->buyerRegistry?->find($buyerId) : null;
        $person = $known !== null ? $this->entityManager->find(People::class, $known) : null;
        if ($person instanceof People) {
            // Another document of the same person stays as it is: only an empty registration is completed.
            if ($document !== '' && count($person->getDocument()) === 0) {
                $this->peopleService->addDocument($person, $document);
            }
            if ($email !== '') {
                $this->peopleService->addEmail($person, $email);
            }

            return $person;
        }

        return $this->peopleService->discoveryPeople(
            $document !== '' ? $document : null,
            $email !== '' ? $email : null,
            [],
            $name,
            'F',
        );
    }

    /**
     * The Clientes screen lists the people linked to the company as "client" (#357). Never blocks the order:
     * marketplace:clients:link creates a link that is missing.
     */
    private function linkBuyer(People $provider, People $client): void
    {
        if ($client === $provider) {
            return;
        }
        try {
            $this->peopleService->discoveryLink($provider, $client, 'client');
        } catch (\Throwable $exception) {
            self::$logger?->warning('Mercado Livre buyer was not linked as a client', [
                'provider_id' => $provider->getId(),
                'client_id' => $client->getId(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveOrderStatus(string $remoteStatus, array $shipment = [], array $tags = []): \ControleOnline\Entity\Status
    {
        [$realStatus, $label] = MercadoLivreOrderStatus::resolve($remoteStatus, $shipment, $tags);

        return $this->discoverOrderStatus($realStatus, $label);
    }

    /**
     * Finds the tenant order status by its label, creating it when missing. StatusService::discoveryStatus falls
     * back to any status with the same real_status, which would collapse paid, ready to ship and shipped into one.
     */
    private function discoverOrderStatus(string $realStatus, string $label): \ControleOnline\Entity\Status
    {
        $repository = $this->entityManager->getRepository(\ControleOnline\Entity\Status::class);
        $status = $repository->findOneBy(['status' => $label, 'context' => 'order']);
        if ($status instanceof \ControleOnline\Entity\Status) {
            return $status;
        }

        $status = new \ControleOnline\Entity\Status();
        $status->setRealStatus($realStatus);
        $status->setStatus($label);
        $status->setContext('order');
        $status->setVisibility('public');
        $status->setNotify(0);
        $status->setSystem(0);
        $status->setColor(self::STATUS_COLORS[$label] ?? '');
        $this->entityManager->persist($status);
        $this->entityManager->flush();

        return $status;
    }

    private function resolveProviderUserId(People $provider): string
    {
        $userId = $this->readConfigValue($provider, self::CONFIG_USER_ID);
        if ($userId !== '') {
            return $userId;
        }

        $currentUser = $this->mercadoLivreClient->getCurrentUser($provider);
        $userId = trim((string) ($currentUser['id'] ?? ''));
        if ($userId !== '') {
            $this->materializeProviderSellerId($provider, $userId);
        }

        return $userId;
    }

    private function resolveProviderFromPayload(array $payload): ?People
    {
        $sellerId = $payload['user_id'] ?? $payload['seller_id'] ?? $payload['application_id'] ?? null;

        return $this->resolveProviderFromSellerId($sellerId);
    }

    private function resolveProviderFromSellerId(mixed $sellerId): ?People
    {
        $normalized = trim((string) $sellerId);
        if ($normalized === '') {
            return null;
        }

        $provider = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'seller_id', $normalized, People::class);
        if ($provider instanceof People) {
            return $provider;
        }

        $config = $this->entityManager->createQueryBuilder()
            ->select('config')
            ->from(Config::class, 'config')
            ->andWhere('config.configKey = :configKey')
            ->andWhere('config.configValue IN (:values)')
            ->setParameter('configKey', self::CONFIG_USER_ID)
            ->setParameter('values', [$normalized, json_encode($normalized)])
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $config instanceof Config ? $config->getPeople() : null;
    }

    private function materializeProviderSellerId(People $provider, string $sellerId): void
    {
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'People', (int) $provider->getId(), 'seller_id', $sellerId, 'text', 'mercadolivre');
        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'People', (int) $provider->getId(), 'user_id', $sellerId, 'text', 'mercadolivre');
    }

    private function isMergedProduct(Product $product): bool
    {
        return $this->productMerge !== null && (int) $product->getId() > 0
            && $this->productMerge->isMerged((int) $product->getId());
    }

    /** Main product of a duplicate merged by mercadolivre:products:merge-duplicates (#206), or the product itself. */
    private function canonicalProduct(Product $product): Product
    {
        if (!$this->isMergedProduct($product)) {
            return $product;
        }
        $main = $this->entityManager->find(Product::class, $this->productMerge->canonicalProductId((int) $product->getId()));

        return $main instanceof Product ? $main : $product;
    }

    private function findProductByRemoteId(string $remoteId): ?Product
    {
        $product = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'id', $remoteId, Product::class);

        return $product instanceof Product ? $product : null;
    }

    private function findOrderByRemoteId(string $remoteId): ?Order
    {
        $order = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'id', $remoteId, Order::class);
        if ($order instanceof Order) {
            return $order;
        }

        $order = $this->entityManager->getRepository(Order::class)->findOneBy([
            'app' => Order::APP_MERCADO_LIVRE,
            'externalCode' => $remoteId,
        ]);

        return $order instanceof Order ? $order : null;
    }

    private function discoverProductUnity(): ProductUnity
    {
        $unity = $this->entityManager->getRepository(ProductUnity::class)->findOneBy([
            'productUnit' => 'UN',
        ]);

        if ($unity instanceof ProductUnity) {
            return $unity;
        }

        $unity = new ProductUnity();
        $unity->setProductUnit('UN');
        $unity->setUnitType('I');
        $unity->setDescription('Unidade');
        $this->entityManager->persist($unity);
        $this->entityManager->flush();

        return $unity;
    }

    private function discoverCategory(People $provider, string $name): Category
    {
        $category = $this->entityManager->getRepository(Category::class)->findOneBy([
            'company' => $provider,
            'context' => 'products',
            'name' => $name,
        ]);

        if ($category instanceof Category) {
            return $category;
        }

        $category = new Category();
        $category->setCompany($provider);
        $category->setContext('products');
        $category->setName($name);
        $category->setIcon('shopping-bag');
        $category->setColor('#FFE600');
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function resolveMercadoLivreCategory(People $provider, array $item): Category
    {
        $categoryId = trim((string) ($item['category_id'] ?? ''));
        if ($categoryId === '') {
            return $this->discoverCategory($provider, 'Mercado Livre');
        }

        $categoryPayload = $this->mercadoLivreClient->getCategory($categoryId, $provider);
        if (!is_array($categoryPayload)) {
            return $this->discoverCategory($provider, 'Mercado Livre');
        }

        $path = is_array($categoryPayload['path_from_root'] ?? null) ? $categoryPayload['path_from_root'] : [];
        if ($path === []) {
            $path[] = [
                'id' => $categoryPayload['id'] ?? $categoryId,
                'name' => $categoryPayload['name'] ?? 'Mercado Livre',
            ];
        }

        $parent = null;
        $leaf = null;
        foreach ($path as $pathCategory) {
            if (!is_array($pathCategory)) {
                continue;
            }

            $name = trim((string) ($pathCategory['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $leaf = $this->discoverCategoryNode(
                $provider,
                $name,
                $parent,
                trim((string) ($pathCategory['id'] ?? ''))
            );
            $parent = $leaf;
        }

        return $leaf instanceof Category ? $leaf : $this->discoverCategory($provider, 'Mercado Livre');
    }

    private function discoverCategoryNode(People $provider, string $name, ?Category $parent, string $remoteId): Category
    {
        $category = $this->entityManager->getRepository(Category::class)->findOneBy([
            'company' => $provider,
            'context' => 'products',
            'name' => $this->limitText($name, 100),
            'parent' => $parent,
        ]);

        if (!$category instanceof Category) {
            $category = new Category();
            $category->setCompany($provider);
            $category->setContext('products');
            $category->setName($this->limitText($name, 100));
            $category->setParent($parent);
            $category->setIcon('tag');
            $category->setColor('#FFE600');
            $this->entityManager->persist($category);
            $this->entityManager->flush();
        }

        if ($remoteId !== '') {
            $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Category', (int) $category->getId(), 'id', $remoteId, 'text', 'mercadolivre');
        }

        return $category;
    }

    private function linkProductCategory(Product $product, Category $category): void
    {
        $link = $this->entityManager->getRepository(ProductCategory::class)->findOneBy([
            'product' => $product,
            'category' => $category,
        ]);

        if ($link instanceof ProductCategory) {
            return;
        }

        $link = new ProductCategory();
        $link->setProduct($product);
        $link->setCategory($category);
        $this->entityManager->persist($link);
    }

    private function unlinkGenericMercadoLivreCategory(Product $product, People $provider, Category $linkedCategory): void
    {
        $genericCategory = $this->entityManager->getRepository(Category::class)->findOneBy([
            'company' => $provider,
            'context' => 'products',
            'name' => 'Mercado Livre',
        ]);

        if (!$genericCategory instanceof Category || $genericCategory->getId() === $linkedCategory->getId()) {
            return;
        }

        $link = $this->entityManager->getRepository(ProductCategory::class)->findOneBy([
            'product' => $product,
            'category' => $genericCategory,
        ]);

        if ($link instanceof ProductCategory) {
            $this->entityManager->remove($link);
        }
    }

    private function resolveItemDescription(string $remoteId, People $provider): string
    {
        $description = $this->mercadoLivreClient->getItemDescription($remoteId, $provider);
        if (!is_array($description)) {
            return '';
        }

        foreach (['plain_text', 'text'] as $field) {
            $value = trim((string) ($description[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function syncProductPictures(Product $product, People $provider, mixed $pictures): void
    {
        if (!$product->getId() || !is_array($pictures)) {
            return;
        }

        foreach ($pictures as $picture) {
            if (!is_array($picture)) {
                continue;
            }

            $url = trim((string) ($picture['secure_url'] ?? $picture['url'] ?? ''));
            if ($url === '') {
                continue;
            }

            $file = $this->resolvePictureFile($provider, $url, trim((string) ($picture['id'] ?? '')));
            if (!$file instanceof File) {
                continue;
            }

            $this->linkProductFile($product, $file);
        }
    }

    private function resolvePictureFile(People $provider, string $url, string $pictureId): ?File
    {
        $file = $this->extraDataService->getEntityByExtraData(self::APP_CONTEXT, 'source_url', $url, File::class);
        if ($file instanceof File) {
            return $file;
        }

        $download = $this->mercadoLivreClient->downloadPublicFile($url);
        if (!is_array($download)) {
            return null;
        }

        $contentType = strtolower(trim((string) ($download['content_type'] ?? 'application/octet-stream')));
        if (!str_starts_with($contentType, 'image/')) {
            return null;
        }

        $extension = $this->extensionFromContentType($contentType);
        $fileName = $this->limitText(($pictureId !== '' ? $pictureId : hash('sha256', $url)) . '.' . $extension, 255);
        $file = $this->fileService->addFile(
            $provider,
            (string) $download['content'],
            'product',
            $fileName,
            'image',
            $extension,
            true
        );

        $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'File', (int) $file->getId(), 'source_url', $url, 'text', 'mercadolivre');
        if ($pictureId !== '') {
            $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'File', (int) $file->getId(), 'id', $pictureId, 'text', 'mercadolivre');
        }

        return $file;
    }

    private function linkProductFile(Product $product, File $file): void
    {
        $link = $this->entityManager->getRepository(ProductFile::class)->findOneBy([
            'product' => $product,
            'file' => $file,
        ]);

        if ($link instanceof ProductFile) {
            return;
        }

        $link = new ProductFile();
        $link->setProduct($product);
        $link->setFile($file);
        $this->entityManager->persist($link);
    }

    private function extensionFromContentType(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return match ($type) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };
    }

    private function normalizeMercadoLivreAttributes(mixed $attributes): array
    {
        if (!is_array($attributes)) {
            return [];
        }

        return array_values(array_filter(array_map(static function (mixed $attribute): ?array {
            if (!is_array($attribute)) {
                return null;
            }

            $id = trim((string) ($attribute['id'] ?? ''));
            $name = trim((string) ($attribute['name'] ?? ''));
            $value = trim((string) ($attribute['value_name'] ?? $attribute['value_id'] ?? ''));

            if ($id === '' && $name === '' && $value === '') {
                return null;
            }

            return array_filter([
                'id' => $id !== '' ? $id : null,
                'name' => $name !== '' ? $name : null,
                'value' => $value !== '' ? $value : null,
            ], static fn(mixed $field): bool => $field !== null && $field !== '');
        }, $attributes)));
    }

    private function normalizeMercadoLivrePictures(mixed $pictures): array
    {
        if (!is_array($pictures)) {
            return [];
        }

        return array_values(array_filter(array_map(static function (mixed $picture): ?array {
            if (!is_array($picture)) {
                return null;
            }

            $url = trim((string) ($picture['secure_url'] ?? $picture['url'] ?? ''));
            if ($url === '') {
                return null;
            }

            return array_filter([
                'id' => trim((string) ($picture['id'] ?? '')) ?: null,
                'url' => $url,
                'size' => trim((string) ($picture['size'] ?? '')) ?: null,
                'max_size' => trim((string) ($picture['max_size'] ?? '')) ?: null,
            ], static fn(mixed $field): bool => $field !== null && $field !== '');
        }, $pictures)));
    }

    private function findShopShowcase(People $provider): ?ProductShowcase
    {
        $shopDomain = $this->readConfigValue($provider, self::CONFIG_SHOP_DOMAIN);
        $repository = $this->entityManager->getRepository(ProductShowcase::class);

        if ($shopDomain !== '') {
            $showcase = $this->entityManager->createQueryBuilder()
                ->select('showcase')
                ->from(ProductShowcase::class, 'showcase')
                ->innerJoin('showcase.peopleDomain', 'peopleDomain')
                ->andWhere('showcase.company = :provider')
                ->andWhere('showcase.integrationKey = :integrationKey')
                ->andWhere('peopleDomain.domain = :domain')
                ->setParameter('provider', $provider)
                ->setParameter('integrationKey', 'shop')
                ->setParameter('domain', $shopDomain)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if ($showcase instanceof ProductShowcase) {
                return $showcase;
            }
        }

        $showcase = $repository->findOneBy([
            'company' => $provider,
            'integrationKey' => 'shop',
            'externalStoreCode' => self::DEFAULT_SHOP_SOURCE,
        ]);

        if ($showcase instanceof ProductShowcase) {
            return $showcase;
        }

        $showcase = $this->entityManager->createQueryBuilder()
            ->select('showcase')
            ->from(ProductShowcase::class, 'showcase')
            ->leftJoin('showcase.peopleDomain', 'peopleDomain')
            ->andWhere('showcase.company = :provider')
            ->andWhere('showcase.integrationKey = :integrationKey')
            ->andWhere('showcase.active = :active')
            ->andWhere('(peopleDomain.domain LIKE :loja OR showcase.name LIKE :lojaName)')
            ->setParameter('provider', $provider)
            ->setParameter('integrationKey', 'shop')
            ->setParameter('active', true)
            ->setParameter('loja', 'loja.%')
            ->setParameter('lojaName', '%Loja%')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $showcase instanceof ProductShowcase ? $showcase : null;
    }

    private function resolveShowcaseForImport(People $provider, mixed $showcaseId): ?ProductShowcase
    {
        $normalizedId = (int) preg_replace('/\D+/', '', (string) $showcaseId);
        if ($normalizedId <= 0) {
            return null;
        }

        $showcase = $this->entityManager->getRepository(ProductShowcase::class)->find($normalizedId);
        if (!$showcase instanceof ProductShowcase || $showcase->getCompany()->getId() !== $provider->getId()) {
            return null;
        }

        return $showcase;
    }

    private function listImportShowcases(People $provider): array
    {
        $showcases = $this->entityManager->getRepository(ProductShowcase::class)->findBy([
            'company' => $provider,
            'active' => true,
        ], ['name' => 'ASC']);

        return array_map(static fn(ProductShowcase $showcase): array => [
            'id' => $showcase->getId(),
            'name' => $showcase->getName(),
            'integration_key' => $showcase->getIntegrationKey(),
            'external_store_code' => $showcase->getExternalStoreCode(),
            'domain' => $showcase->getPeopleDomain()?->getDomain(),
        ], $showcases);
    }

    private function upsertShowcaseItem(
        ProductShowcase $showcase,
        Product $product,
        string $externalCode,
        float $price,
        array $settings,
        bool $active
    ): ProductShowcaseItem {
        $item = $this->entityManager->getRepository(ProductShowcaseItem::class)->findOneBy([
            'showcase' => $showcase,
            'product' => $product,
        ]);

        if (!$item instanceof ProductShowcaseItem) {
            $item = new ProductShowcaseItem();
            $item->setShowcase($showcase);
            $item->setProduct($product);
            $this->entityManager->persist($item);
        }

        $settings = array_filter($settings, static fn(mixed $value): bool => $value !== null && $value !== '');
        $item->setExternalCode($externalCode);
        $item->setPrice($price);
        $item->setActive($active);
        $item->setPublished($active);
        $item->setSyncHash(hash('sha256', json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)));
        $item->setSyncSyncedAt(new \DateTimeImmutable());
        $item->setSettings(array_merge($item->getSettings(), $settings));

        return $item;
    }

    private function findShowcaseItemByRemoteCode(string $remoteCode, People $provider): ?ProductShowcaseItem
    {
        if ($remoteCode === '') {
            return null;
        }

        $item = $this->entityManager->createQueryBuilder()
            ->select('item')
            ->from(ProductShowcaseItem::class, 'item')
            ->innerJoin('item.showcase', 'showcase')
            ->andWhere('showcase.company = :provider')
            ->andWhere('item.externalCode = :remoteCode')
            ->setParameter('provider', $provider)
            ->setParameter('remoteCode', $remoteCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $item instanceof ProductShowcaseItem ? $item : null;
    }

    /**
     * Upserts a Mercado Livre listing mark of the product (extra_data, context MercadoLivre), clearing it
     * when the listing no longer carries it. ExtraDataService::upsertExtraDataValue ignores empty values,
     * so an empty value blanks the stored rows here instead (api-platform-integration#381).
     */
    private function syncProductListingMark(int $productId, string $fieldName, string $value): void
    {
        if ($productId <= 0) {
            return;
        }
        $value = trim($value);
        if ($value !== '') {
            $this->extraDataService->upsertExtraDataValue(self::APP_CONTEXT, 'Product', $productId, $fieldName, $value, 'text', 'mercadolivre');

            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE extra_data
                SET data_value = ''
              WHERE entity_name = 'Product'
                AND entity_id = :id
                AND data_value <> ''
                AND extra_fields_id IN (SELECT id FROM extra_fields WHERE context = :context AND field_name = :field)",
            ['id' => (string) $productId, 'context' => self::APP_CONTEXT, 'field' => $fieldName]
        );
    }

    private function countImportedProducts(People $provider): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(DISTINCT ed.entity_id)
               FROM extra_data ed
               INNER JOIN extra_fields ef ON ef.id = ed.extra_fields_id
               INNER JOIN product p ON p.id = ed.entity_id
              WHERE ef.context = :context
                AND ef.field_name = 'id'
                AND LOWER(ed.entity_name) = 'product'
                AND p.company_id = :provider_id",
            [
                'context' => self::APP_CONTEXT,
                'provider_id' => $provider->getId(),
            ]
        );
    }

    private function getProviderState(People $provider): array
    {
        $otherInformations = $provider->getOtherInformations(true);
        $state = is_object($otherInformations) && isset($otherInformations->{self::APP_CONTEXT})
            ? $otherInformations->{self::APP_CONTEXT}
            : [];

        return json_decode(json_encode($state), true) ?: [];
    }

    private function storeProviderState(People $provider, array $state): void
    {
        $currentState = $this->getProviderState($provider);
        $provider->addOtherInformations(self::APP_CONTEXT, array_merge($currentState, $state));
        $this->entityManager->persist($provider);
        $this->entityManager->flush();
    }

    private function storeWebhookState(People $provider, array $webhook, array $payload, array $extra = []): void
    {
        $this->storeProviderState($provider, array_merge([
            'last_webhook_event_id' => $webhook['event_id'] ?? null,
            'last_webhook_event_type' => $webhook['event_type'] ?? $payload['topic'] ?? null,
            'last_webhook_resource' => $webhook['resource'] ?? $payload['resource'] ?? null,
            'last_webhook_received_at' => $webhook['received_at'] ?? date('Y-m-d H:i:s'),
            'last_webhook_processed_at' => date('Y-m-d H:i:s'),
        ], $extra));
    }

    /** Company option of the Mercado Livre settings: print the simplified DANFE page with the label (default off). */
    public const LABEL_PRINT_DANFE_CONFIG = 'mercadolivre-labels-print-danfe';

    public function isLabelDanfeEnabled(People $provider): bool
    {
        return in_array(strtolower($this->readConfigValue($provider, self::LABEL_PRINT_DANFE_CONFIG)), ['1', 'true', 'yes', 'on'], true);
    }

    public function setLabelDanfeEnabled(People $provider, bool $enabled): void
    {
        $this->persistProviderConfig($provider, self::LABEL_PRINT_DANFE_CONFIG, $enabled ? '1' : '0');
    }

    private function readConfigValue(People $provider, string $key): string
    {
        $value = trim((string) ($this->configService->getConfig($provider, $key) ?? ''));
        if ($value === '') {
            return '';
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            if (is_scalar($decoded)) {
                return trim((string) $decoded);
            }
        } catch (\JsonException) {
        }

        return $value;
    }

    private function persistProviderConfig(People $provider, string $key, string $value): void
    {
        $config = $this->configService->discoveryConfig($provider, $key);
        if (!$config instanceof Config) {
            return;
        }

        if (!$config->getModule() instanceof Module) {
            $config->setModule($this->resolveConfigModule());
        }

        $config->setConfigValue($value);
        $config->setVisibility('private');
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }

    private function resolveConfigModule(): Module
    {
        return $this->configService->discoveryModule(
            self::CONFIG_MODULE_NAME,
            '$primary',
            'link',
            'Integracoes'
        );
    }

    private function buildOAuthCallbackUrl(string $apiBaseUrl, string $appDomain): string
    {
        return OAuthRedirectBase::resolve($apiBaseUrl) . '/oauth/mercadolivre/return';
    }

    private function resolveOAuthRedirectUri(string $apiBaseUrl, string $appDomain): string
    {
        return $this->buildOAuthCallbackUrl($apiBaseUrl, $appDomain);
    }

    private function resolveOAuthExchangeRedirectUri(string $redirectUri, array $payload): string
    {
        $stateRedirectUri = trim((string) ($payload['redirect_uri'] ?? ''));

        if ($stateRedirectUri !== '') {
            return $stateRedirectUri;
        }

        return trim($redirectUri);
    }

    private function createPkceState(People $provider, string $redirectUri): array
    {
        $verifier = $this->base64UrlEncode(random_bytes(48));
        $nonce = $this->base64UrlEncode(random_bytes(24));
        $challenge = $this->base64UrlEncode(hash('sha256', $verifier, true));

        $this->storeProviderState($provider, [
            'oauth_pkce' => [
                'nonce' => $nonce,
                'code_verifier' => $verifier,
                'redirect_uri' => $redirectUri,
                'issued_at' => time(),
            ],
        ]);

        return [
            'nonce' => $nonce,
            'challenge' => $challenge,
        ];
    }

    private function resolvePkceVerifier(People $provider, array $payload, string $redirectUri): string
    {
        $nonce = trim((string) ($payload['oauth_nonce'] ?? ''));
        if ($nonce === '') {
            return '';
        }

        $pkce = $this->getProviderState($provider)['oauth_pkce'] ?? null;
        if (!is_array($pkce)) {
            return '';
        }

        if (!hash_equals(trim((string) ($pkce['nonce'] ?? '')), $nonce)) {
            return '';
        }

        if (trim((string) ($pkce['redirect_uri'] ?? '')) !== trim($redirectUri)) {
            return '';
        }

        $issuedAt = (int) ($pkce['issued_at'] ?? 0);
        if ($issuedAt <= 0 || $issuedAt < (time() - 3600)) {
            return '';
        }

        return trim((string) ($pkce['code_verifier'] ?? ''));
    }

    private function formatOAuthExchangeError(?array $token): array
    {
        if (!is_array($token)) {
            return [
                'code' => 'empty_token_response',
                'message' => 'Mercado Livre nao retornou o token de acesso.',
            ];
        }

        $code = trim((string) (
            $token['error']
            ?? $token['code']
            ?? $token['status']
            ?? 'token_exchange_failed'
        ));

        $message = trim((string) (
            $token['message']
            ?? $token['error_description']
            ?? $token['description']
            ?? ''
        ));

        if ($message === '' && is_array($token['cause'] ?? null)) {
            foreach ($token['cause'] as $cause) {
                if (is_array($cause)) {
                    $message = trim((string) ($cause['message'] ?? $cause['description'] ?? ''));
                    if ($message !== '') {
                        break;
                    }
                }
            }
        }

        return [
            'code' => $code !== '' ? substr($code, 0, 80) : 'token_exchange_failed',
            'message' => $message !== '' ? substr($message, 0, 180) : 'Nao foi possivel concluir a autorizacao no Mercado Livre.',
        ];
    }

    private function encodeOAuthState(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        $encodedPayload = $this->base64UrlEncode($json);
        $signature = hash_hmac('sha256', $encodedPayload, $this->resolveStateSecret());

        return $this->base64UrlEncode(json_encode([
            'payload' => $encodedPayload,
            'signature' => $signature,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}');
    }

    private function decodeOAuthState(string $state): ?array
    {
        $decoded = json_decode($this->base64UrlDecode($state), true);
        if (!is_array($decoded)) {
            return null;
        }

        $payload = trim((string) ($decoded['payload'] ?? ''));
        $signature = trim((string) ($decoded['signature'] ?? ''));
        if ($payload === '' || $signature === '') {
            return null;
        }

        $expectedSignature = hash_hmac('sha256', $payload, $this->resolveStateSecret());
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        $payloadData = json_decode($this->base64UrlDecode($payload), true);
        if (!is_array($payloadData)) {
            return null;
        }

        $issuedAt = (int) ($payloadData['issued_at'] ?? 0);
        if ($issuedAt <= 0 || $issuedAt < (time() - 3600)) {
            return null;
        }

        return $payloadData;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }

    private function normalizeOAuthDomain(mixed $domain): string
    {
        if (!is_string($domain)) {
            return '';
        }

        $domain = strtolower(trim($domain));
        if ($domain === '' || in_array($domain, ['undefined', 'null', 'false'], true)) {
            return '';
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $domain)) {
            $host = parse_url($domain, PHP_URL_HOST);
            $domain = is_string($host) ? $host : '';
        }

        $domain = preg_replace('/[\/?#].*$/', '', $domain) ?? '';
        $domain = preg_replace('/[^a-z0-9.:-]/', '', $domain) ?? '';

        return $domain;
    }

    private function resolveClientId(?People $provider = null): string
    {
        return $this->resolveConfiguredValue(
            $provider,
            [self::CONFIG_CLIENT_ID, 'OAUTH_MERCADO_LIVRE_APP_ID', 'mercado_livre_app_id', 'mercadolivre_app_id'],
            ['OAUTH_MERCADO_LIVRE_CLIENT_ID', 'OAUTH_MERCADO_LIVRE_APP_ID']
        );
    }

    private function resolveClientSecret(?People $provider = null): string
    {
        return $this->resolveConfiguredValue(
            $provider,
            [self::CONFIG_CLIENT_SECRET, 'OAUTH_MERCADO_LIVRE_APP_SECRET', 'mercado_livre_app_secret', 'mercadolivre_app_secret'],
            ['OAUTH_MERCADO_LIVRE_CLIENT_SECRET', 'OAUTH_MERCADO_LIVRE_APP_SECRET']
        );
    }

    private function resolveConfiguredValue(?People $provider, array $configKeys, array $environmentKeys): string
    {
        foreach ($this->resolveConfigCompanies($provider) as $company) {
            foreach ($configKeys as $configKey) {
                $configuredValue = $this->readConfigValue($company, $configKey);
                if ($configuredValue !== '') {
                    return $configuredValue;
                }
            }
        }

        foreach ($environmentKeys as $environmentKey) {
            $environmentValue = trim((string) (
                $_ENV[$environmentKey]
                ?? $_SERVER[$environmentKey]
                ?? getenv($environmentKey)
                ?: ''
            ));

            if ($environmentValue !== '') {
                return $environmentValue;
            }
        }

        return '';
    }

    /**
     * Integration app credentials belong to the domain main company; seller tokens
     * still remain scoped to the selected provider.
     */
    private function resolveConfigCompanies(?People $provider): array
    {
        $companies = [];

        if ($provider instanceof People) {
            $companies[] = $provider;
        }

        try {
            $mainCompany = $this->peopleRoleService->getMainCompany();
            if ($mainCompany instanceof People) {
                foreach ($companies as $company) {
                    if ((int) $company->getId() === (int) $mainCompany->getId()) {
                        return $companies;
                    }
                }

                $companies[] = $mainCompany;
            }
        } catch (\Throwable) {
        }

        $tenantMainCompany = $this->entityManager->getRepository(People::class)->find(1);
        if ($tenantMainCompany instanceof People) {
            foreach ($companies as $company) {
                if ((int) $company->getId() === (int) $tenantMainCompany->getId()) {
                    return $companies;
                }
            }

            $companies[] = $tenantMainCompany;
        }

        return $companies;
    }

    private function resolveStateSecret(): string
    {
        return trim((string) (
            $_ENV['OAUTH_MERCADO_LIVRE_STATE_SECRET']
            ?? $_SERVER['OAUTH_MERCADO_LIVRE_STATE_SECRET']
            ?? $_ENV['APP_SECRET']
            ?? $_SERVER['APP_SECRET']
            ?? 'mercadolivre'
        ));
    }

    private function normalizeReturnUrl(mixed $returnUrl): string
    {
        $returnUrl = trim((string) $returnUrl);
        if ($returnUrl === '') {
            return '/integrations-page';
        }

        return $returnUrl;
    }

    private function decodeJson(?string $json): array
    {
        if (!is_string($json) || trim($json) === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function extractResourceId(string $resource): string
    {
        $resource = trim($resource);
        $parts = array_values(array_filter(explode('/', $resource), static fn(string $part): bool => $part !== ''));

        return (string) end($parts);
    }

    private function buildSku(string $remoteId): string
    {
        $normalized = preg_replace('/[^A-Za-z0-9]/', '', $remoteId);

        return substr('ML' . $normalized, 0, 32);
    }

    /** Order date columns are mutable "datetime": DateTimeImmutable fails on flush and closes the EntityManager. */
    private function parseDate(mixed $value): ?\DateTime
    {
        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return (new \DateTime($normalized))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Throwable) {
            return null;
        }
    }

    private function maskValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return str_repeat('*', max(8, min(16, strlen($value))));
    }

    private function limitText(string $value, int $limit): string
    {
        return function_exists('mb_substr')
            ? mb_substr($value, 0, $limit, 'UTF-8')
            : substr($value, 0, $limit);
    }
}
