<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\Connection;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Library\PriceIntelligence\ChannelFees;
use ControleOnline\Library\PriceIntelligence\Comparison;
use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;
use ControleOnline\Service\ComprasParaguai\ComprasParaguaiSettings;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\MercadoLivre\MercadoLivreFees;
use ControleOnline\Service\SupplierAutomation\SupplierAutomationRules;
use Doctrine\ORM\EntityManagerInterface;

/** Company side of the price intelligence: settings, comparison and the runs of the collectors (#576, #577, #604). */
class PriceIntelligenceService
{
    /** Company tax on a sale, the same one the automatic price uses (MercadoLivreFeesService, #664). */
    private const CONFIG_TAX_PERCENT = 'auto-manage-price-tax-pct';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly SupplierItems $supplierItems,
        private readonly CompetitorPriceService $competitorPrices,
        private readonly MercadoLivreCompetitorSource $mercadoLivre,
        private readonly WhatsAppCatalogService $whatsAppCatalog,
        private readonly ChannelProducts $channelProducts,
    ) {
    }

    /** @return array<string, mixed> */
    public function settings(People $company): array
    {
        return IntelligenceSettings::normalize($this->read($company, IntelligenceSettings::CONFIG));
    }

    /** @return array<string, mixed> everything the configuration screen edits */
    public function screenSettings(People $company): array
    {
        return [
            'intelligence' => $this->settings($company),
            'comprasparaguai' => $this->read($company, ComprasParaguaiSettings::CONFIG)
                + ['enabled' => false, 'categories' => [], 'interval_days' => 7, 'max_pages' => 200],
            // Channels read automatically; the others take typed prices.
            'automatic_channels' => [IntelligenceSettings::CHANNEL_MERCADO_LIVRE],
            // Channels whose selling fees were read from the marketplace API; the others show no calculated price.
            'fee_channels' => array_keys(array_filter($this->pricingContext($company)['fees'])),
        ];
    }

    /** @param array<string, mixed> $payload blocks "intelligence" and/or "comprasparaguai" @throws \InvalidArgumentException */
    public function saveSettings(People $company, array $payload): void
    {
        if (is_array($payload['comprasparaguai'] ?? null)) {
            $input = $payload['comprasparaguai'];
            $current = $this->read($company, ComprasParaguaiSettings::CONFIG);
            $next = $input + $current;
            try {
                $next['categories'] = \ControleOnline\Service\ComprasParaguai\ComprasParaguaiQuoteService::categoriesOf($next);
            } catch (\Throwable) {
                throw new \InvalidArgumentException('invalid_category');
            }
            $next['enabled'] = !empty($next['enabled']);
            $next['interval_days'] = min(90, max(1, (int) ($next['interval_days'] ?? 7)));
            $next['max_pages'] = min(2000, max(1, (int) ($next['max_pages'] ?? 200)));
            $this->write($company, ComprasParaguaiSettings::CONFIG, $next);
        }
        if (is_array($payload['intelligence'] ?? null)) {
            $this->write($company, IntelligenceSettings::CONFIG, IntelligenceSettings::normalize($payload['intelligence']));
        }
    }

    /** @return list<array<string, mixed>> */
    public function opportunities(People $company, ?string $source = null, ?string $search = null): array
    {
        $context = $this->pricingContext($company);

        return Comparison::opportunities(
            $this->supplierItems->of((int) $company->getId(), $source, $search),
            $this->competitorPrices->all((int) $company->getId(), $context['settings']),
            $context['settings'],
            $context['fees']
        );
    }

    /**
     * Settings with the company tax and packaging resolved, plus the fees of each channel read from its API
     * (null = not connected / not readable: no price is calculated for that channel).
     *
     * @return array{settings: array<string, mixed>, fees: array<string, array<string, mixed>|null>, snapshot: array<string, mixed>}
     */
    public function pricingContext(People $company): array
    {
        $settings = $this->settings($company);
        $tax = $this->configService->getConfig($company, self::CONFIG_TAX_PERCENT, true);
        foreach ($settings['channels'] as &$channel) {
            $channel['tax_percent'] ??= is_numeric($tax) ? min(90.0, max(0.0, (float) $tax)) : 0.0;
        }
        unset($channel);
        $settings['cost']['packaging'] = MercadoLivreFees::packagingTotal(MercadoLivreFees::normalizePackaging(
            (string) ($this->configService->getConfig($company, MercadoLivreFees::CONFIG_PACKAGING) ?? '')
        ));
        $snapshot = $this->read($company, MercadoLivreFees::CONFIG_FEES);
        $fees = array_fill_keys(array_keys($settings['channels']), null);
        $fees[IntelligenceSettings::CHANNEL_MERCADO_LIVRE] = ChannelFees::mercadoLivre($snapshot);

        return ['settings' => $settings, 'fees' => $fees, 'snapshot' => $snapshot];
    }

    /** Reads competitor prices for the supplier items and for the company's own products listed in the channel. @return array<string, mixed> */
    public function collectCompetitorPrices(People $company, bool $dryRun = true, ?int $deadline = null): array
    {
        $settings = $this->settings($company);
        if (empty($settings['channels'][IntelligenceSettings::CHANNEL_MERCADO_LIVRE]['enabled'])) {
            return ['skipped' => 'mercadolivre channel disabled'];
        }
        $items = $this->supplierItems->of((int) $company->getId());
        foreach ($this->channelProducts->of($company) as $product) {
            $items[] = ['ref' => $product['ref'], 'name' => $product['name'], 'own_items' => array_values(array_filter(array_map(static fn (array $l): string => (string) ($l['item'] ?? ''), $product['mercadolivre'])))];
        }

        return $this->competitorPrices->collect((int) $company->getId(), $this->mercadoLivre, $items, $settings, $dryRun, null, $deadline);
    }

    /** Reads the catalogs of the suppliers with WhatsApp on. @return array<string, mixed> */
    public function syncWhatsAppCatalogs(People $company, bool $dryRun = true): array
    {
        $map = $this->read($company, SupplierAutomationRules::CONFIG);
        if (SupplierAutomationRules::activeSuppliers($map, SupplierAutomationRules::WHATSAPP) === []) {
            return [];
        }
        $key = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'WhatsApp']);
        $connection = $this->entityManager->getRepository(Connection::class)->findOneBy(['people' => $company, 'channel' => Connection::CHANNEL_WHATSAPP]);
        $phone = $connection instanceof Connection ? $connection->getPhone() : null;
        $gateway = [
            'server' => (string) ($_ENV['WHATSAPP_SERVER'] ?? $_SERVER['WHATSAPP_SERVER'] ?? getenv('WHATSAPP_SERVER') ?: ''),
            'token' => $key instanceof User ? (string) $key->getApiKey() : '',
            'session_phone' => $phone !== null ? $phone->getDdi() . $phone->getDdd() . $phone->getPhone() : null,
        ];

        return $this->whatsAppCatalog->sync((int) $company->getId(), $map, $gateway, $dryRun);
    }

    /** @return list<People> companies that have a config key */
    public function companiesWith(string $configKey): array
    {
        $companies = [];
        foreach ($this->entityManager->getRepository(Config::class)->findBy(['configKey' => $configKey]) as $config) {
            $company = $config instanceof Config ? $config->getPeople() : null;
            if ($company instanceof People) {
                $companies[(int) $company->getId()] = $company;
            }
        }

        return array_values($companies);
    }

    /** @return array<string, mixed> */
    private function read(People $company, string $key): array
    {
        $value = $this->configService->getConfig($company, $key, true);

        return is_array($value) ? $value : [];
    }

    private function write(People $company, string $key, array $value): void
    {
        $config = $this->configService->discoveryConfig($company, $key);
        $config->setConfigValue(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $config->setVisibility(ConfigService::safeVisibility($key, 'private'));
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }
}
