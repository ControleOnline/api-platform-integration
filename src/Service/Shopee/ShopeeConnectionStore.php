<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

use ControleOnline\Service\Marketplace\PlatformCredential;
use ControleOnline\Entity\Config;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Per-company Shopee shop connection. Shop tokens are private configs of the
 * connected company only; partner credentials (app) may come from the company,
 * the domain main company or the environment.
 */
class ShopeeConnectionStore
{
    public const APP_CONTEXT = 'Shopee';
    public const ACCESS_TOKEN = 'shopee-access-token';
    public const ACCESS_TOKEN_EXPIRES_AT = 'shopee-access-token-expires-at';
    public const REFRESH_TOKEN = 'shopee-refresh-token';
    public const SHOP_ID = 'shopee-shop-id';
    public const PARTNER_ID = 'OAUTH_SHOPEE_PARTNER_ID';
    public const PARTNER_KEY = 'OAUTH_SHOPEE_PARTNER_KEY';
    private const SHOP_KEYS = [self::ACCESS_TOKEN, self::ACCESS_TOKEN_EXPIRES_AT, self::REFRESH_TOKEN, self::SHOP_ID];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly PeopleRoleService $peopleRoleService,
    ) {
    }

    public function isConnected(People $company): bool
    {
        return $this->refreshToken($company) !== '' && $this->shopId($company) > 0;
    }

    /** @return list<People> companies of the current tenant with a connected shop */
    public function connectedCompanies(): array
    {
        $companies = [];
        foreach ($this->entityManager->getRepository(Config::class)->findBy(['configKey' => self::SHOP_ID]) as $config) {
            $people = $config instanceof Config ? $config->getPeople() : null;
            if ($people instanceof People && $this->isConnected($people)) {
                $companies[(int) $people->getId()] = $people;
            }
        }

        return array_values($companies);
    }

    public function shopId(People $company): int
    {
        return (int) $this->read($company, self::SHOP_ID);
    }

    public function refreshToken(People $company): string
    {
        return $this->read($company, self::REFRESH_TOKEN);
    }

    /** Unix time the cached access token stops being valid; null when none is stored. */
    public function accessTokenExpiresAt(People $company): ?int
    {
        $expiresAt = (int) $this->read($company, self::ACCESS_TOKEN_EXPIRES_AT);

        return $expiresAt > 0 ? $expiresAt : null;
    }

    /** Returns the cached access token while it is valid for at least five more minutes. */
    public function cachedAccessToken(People $company): string
    {
        $expiresAt = (int) $this->read($company, self::ACCESS_TOKEN_EXPIRES_AT);

        return $expiresAt > time() + 300 ? $this->read($company, self::ACCESS_TOKEN) : '';
    }

    /** Stores a token pair. Shopee rotates refresh tokens, so both are always replaced together. */
    public function storeTokens(People $company, string $accessToken, string $refreshToken, int $expiresIn): void
    {
        $this->write($company, self::ACCESS_TOKEN, $accessToken);
        $this->write($company, self::ACCESS_TOKEN_EXPIRES_AT, (string) (time() + max(0, $expiresIn)));
        if ($refreshToken !== '') {
            $this->write($company, self::REFRESH_TOKEN, $refreshToken);
        }
    }

    public function storeShopId(People $company, int $shopId): void
    {
        $this->write($company, self::SHOP_ID, (string) $shopId);
    }

    /** Stores the Shopee app credentials (partner id/key) as private configs of the company. */
    public function storePartnerCredentials(People $company, string $partnerId, string $partnerKey): void
    {
        $this->write($company, self::PARTNER_ID, $partnerId);
        $this->write($company, self::PARTNER_KEY, $partnerKey);
    }

    public function hasPartnerCredentials(People $company): bool
    {
        return $this->appCredential($company, self::PARTNER_ID) !== '' && $this->appCredential($company, self::PARTNER_KEY) !== '';
    }

    public function clearConnection(People $company): void
    {
        foreach (self::SHOP_KEYS as $key) {
            $this->write($company, $key, '');
        }
    }

    /** Finds the company that already holds this shop, to block linking one shop to two tenants. */
    public function findCompanyByShopId(int $shopId): ?People
    {
        if ($shopId <= 0) {
            return null;
        }
        foreach ([(string) $shopId, (string) json_encode((string) $shopId)] as $value) {
            $config = $this->entityManager->getRepository(Config::class)->findOneBy([
                'configKey' => self::SHOP_ID,
                'configValue' => $value,
            ]);
            if ($config instanceof Config) {
                return $config->getPeople();
            }
        }

        return null;
    }

    /** Platform environment first (one app for every company); the per-company config is only a fallback. */
    public function appCredential(People $company, string $key): string
    {
        return PlatformCredential::resolve($key, function () use ($company, $key): string {
            foreach ($this->credentialCompanies($company) as $candidate) {
                $value = $this->read($candidate, $key);
                if ($value !== '') {
                    return $value;
                }
            }

            return '';
        });
    }

    public function platformConfigured(People $company): bool
    {
        return $this->hasPartnerCredentials($company);
    }

    public function state(People $company): array
    {
        $info = $company->getOtherInformations(true);
        $state = is_object($info) && isset($info->{self::APP_CONTEXT}) ? $info->{self::APP_CONTEXT} : [];

        return json_decode((string) json_encode($state), true) ?: [];
    }

    public function storeState(People $company, array $state): void
    {
        $company->addOtherInformations(self::APP_CONTEXT, array_merge($this->state($company), $state));
        $this->entityManager->persist($company);
        $this->entityManager->flush();
    }

    private function credentialCompanies(People $company): array
    {
        $companies = [$company];
        try {
            $main = $this->peopleRoleService->getMainCompany();
            if ($main instanceof People && (int) $main->getId() !== (int) $company->getId()) {
                $companies[] = $main;
            }
        } catch (\Throwable) {
        }

        return $companies;
    }

    private function read(People $company, string $key): string
    {
        $value = trim((string) ($this->configService->getConfig($company, $key) ?? ''));
        if ($value === '') {
            return '';
        }
        $decoded = json_decode($value, true);

        return is_scalar($decoded) ? trim((string) $decoded) : $value;
    }

    private function write(People $company, string $key, string $value): void
    {
        $config = $this->configService->discoveryConfig($company, $key);
        if (!$config instanceof Config) {
            return;
        }
        if (!$config->getModule() instanceof Module) {
            $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
        }
        $config->setConfigValue($value);
        $config->setVisibility('private');
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }
}
