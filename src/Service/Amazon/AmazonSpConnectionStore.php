<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Service\Marketplace\PlatformCredential;
use ControleOnline\Entity\Config;
use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Per-company Amazon seller connection. Seller tokens are private configs of the
 * connected company only; app credentials (LWA client) may come from the company,
 * the domain main company or the environment.
 */
class AmazonSpConnectionStore
{
    public const APP_CONTEXT = 'Amazon';
    public const REFRESH_TOKEN = 'amazon-sp-refresh-token';
    public const ACCESS_TOKEN = 'amazon-sp-access-token';
    public const ACCESS_TOKEN_EXPIRES_AT = 'amazon-sp-access-token-expires-at';
    public const SELLER_ID = 'amazon-sp-seller-id';
    public const REGION = 'amazon-sp-region';
    public const MARKETPLACE_IDS = 'amazon-sp-marketplace-ids';
    public const APPLICATION_ID = 'OAUTH_AMAZON_APPLICATION_ID';
    public const CLIENT_ID = 'OAUTH_AMAZON_CLIENT_ID';
    public const CLIENT_SECRET = 'OAUTH_AMAZON_CLIENT_SECRET';
    /** Amazon.com.br lives in the North America SP-API region. */
    public const DEFAULT_REGION = 'na';
    public const DEFAULT_MARKETPLACE_ID = 'A2Q3Y263D00KWC';
    private const SELLER_KEYS = [self::REFRESH_TOKEN, self::ACCESS_TOKEN, self::ACCESS_TOKEN_EXPIRES_AT, self::SELLER_ID];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly PeopleRoleService $peopleRoleService,
    ) {
    }

    public function isConnected(People $company): bool
    {
        return $this->read($company, self::REFRESH_TOKEN) !== '';
    }

    public function sellerId(People $company): string
    {
        return $this->read($company, self::SELLER_ID);
    }

    public function refreshToken(People $company): string
    {
        return $this->read($company, self::REFRESH_TOKEN);
    }

    public function region(People $company): string
    {
        $region = strtolower($this->read($company, self::REGION));

        return in_array($region, ['na', 'eu', 'fe'], true) ? $region : self::DEFAULT_REGION;
    }

    /** @return list<string> */
    public function marketplaceIds(People $company): array
    {
        $ids = array_values(array_filter(array_map('trim', explode(',', $this->read($company, self::MARKETPLACE_IDS)))));

        return $ids !== [] ? $ids : [self::DEFAULT_MARKETPLACE_ID];
    }

    /** Unix time the cached access token stops being valid; null when none is stored. */
    public function accessTokenExpiresAt(People $company): ?int
    {
        $expiresAt = (int) $this->read($company, self::ACCESS_TOKEN_EXPIRES_AT);

        return $expiresAt > 0 ? $expiresAt : null;
    }

    /** Returns the cached access token while it is valid for at least one more minute. */
    public function cachedAccessToken(People $company): string
    {
        $expiresAt = (int) $this->read($company, self::ACCESS_TOKEN_EXPIRES_AT);

        return $expiresAt > time() + 60 ? $this->read($company, self::ACCESS_TOKEN) : '';
    }

    public function storeAccessToken(People $company, string $accessToken, int $expiresIn): void
    {
        $this->write($company, self::ACCESS_TOKEN, $accessToken);
        $this->write($company, self::ACCESS_TOKEN_EXPIRES_AT, (string) (time() + max(0, $expiresIn)));
    }

    public function storeConnection(People $company, string $refreshToken, string $sellerId): void
    {
        $this->write($company, self::REFRESH_TOKEN, $refreshToken);
        $this->write($company, self::SELLER_ID, $sellerId);
        $this->write($company, self::ACCESS_TOKEN, '');
        $this->write($company, self::ACCESS_TOKEN_EXPIRES_AT, '0');
    }

    public function clearConnection(People $company): void
    {
        foreach (self::SELLER_KEYS as $key) {
            $this->write($company, $key, '');
        }
    }

    /** Finds the company that already holds this seller, to block linking one seller to two tenants. */
    public function findCompanyBySellerId(string $sellerId): ?People
    {
        if ($sellerId === '') {
            return null;
        }
        foreach ([$sellerId, (string) json_encode($sellerId)] as $value) {
            $config = $this->entityManager->getRepository(Config::class)->findOneBy([
                'configKey' => self::SELLER_ID,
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
        return $this->appCredential($company, self::APPLICATION_ID) !== '' && $this->appCredential($company, self::CLIENT_ID) !== '' && $this->appCredential($company, self::CLIENT_SECRET) !== '';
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
