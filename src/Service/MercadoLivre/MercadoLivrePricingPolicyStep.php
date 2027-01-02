<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Competition/catalog policy and Full burn step of the single price routine (api-platform-products#72,
 * api-platform-integration#767). Split from MercadoLivrePricingAutomationService, which keeps the push of the range.
 */
class MercadoLivrePricingPolicyStep
{
    private const SETTINGS_CLASS = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingSettings';
    private const POLICY_CLASS = 'ControleOnline\\Service\\AutoManage\\MercadoLivreAutoPricingPolicy';

    private ?MercadoLivreCompetitionStore $competitionStore = null;
    /** @var array<int, array{0: mixed, 1: mixed}> company id => company config and product overrides (#72) */
    private array $settings = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ExtraDataService $extraDataService,
        private readonly ConfigService $configService,
        private readonly MercadoLivreFullAgeService $fullAges,
    ) {}

    /**
     * Decision of the competition/catalog policy for one product (api-platform-products#72), as the registry line
     * (MercadoLivreAutoPricingPolicy::record). Null when the products package does not have the policy, or there is
     * neither a competition reading nor a Full burn stage (nothing to decide).
     *
     * Facts: the ERP minimum is the current minimum and the floor of every rule but the burn, which only goes below
     * it through the burn ceiling (proven Full age + total cost, products#26). The raise of a listing outside the
     * catalog is only applied when the company saved its own outsideCatalog rule; with the default it is a suggestion.
     *
     * @return array<string, mixed>|null
     */
    public function decide(People $company, int $productId, array $range, MercadoLivrePricingAutomationService $pricing): ?array
    {
        $settings = $this->productSettings($company, $productId);
        if ($settings === null || !class_exists(self::POLICY_CLASS)) {
            return null;
        }
        $this->competitionStore ??= new MercadoLivreCompetitionStore($this->entityManager, $this->extraDataService);
        $reading = $this->competitionStore->find($productId);
        $hasReading = is_array($reading) && ($reading['status'] ?? '') !== '';

        // Full burn facts (#767): proven age in Full and the total cost proven by the real components (products#26).
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $burn = (array) ($settings['fullBurn'] ?? []);
        $days = !empty($range['in_full']) ? MercadoLivreFullBurn::ageDays($this->fullAges->find($productId), $now) : null;
        $stage = MercadoLivreFullBurn::stage($burn, $days);
        if (!$hasReading && $stage === null) {
            return null;
        }
        $reading = $hasReading ? $reading : [];
        $cost = MercadoLivreFullBurn::costFacts($range['components'] ?? null, $range['pricing_status'] ?? null, (float) ($range['cost_minimum'] ?? $range['minimum']), (bool) $range['real_cost']);
        $ourPrice = is_numeric($reading['our_price'] ?? null) ? (float) $reading['our_price'] : null;
        $reference = null;
        if ($stage !== null) {
            // The band discount is accumulated over ONE reference price (the price when the burn started), so a
            // new trigger never compounds the discount over a price the burn already lowered.
            $state = $this->fullAges->findState($productId);
            $reference = is_numeric($state['reference_price'] ?? null) && (float) $state['reference_price'] > 0
                ? (float) $state['reference_price']
                : ($ourPrice ?? (($item = $pricing->remoteItemId($productId)) !== '' ? $pricing->livePrice($company, $item) : null));
        }

        $policyClass = self::POLICY_CLASS;
        $decision = $policyClass::decide(MercadoLivreFullBurn::withDailyStep($settings, $days), [
            'catalog' => ($reading['no_data_reason'] ?? null) !== 'not_in_catalog',
            'current_price' => $stage !== null ? $reference : $ourPrice,
            'current_minimum' => (float) $range['minimum'],
            'competition' => [
                'status' => $reading['status'] ?? null,
                'price_to_win' => $reading['price_to_win'] ?? null,
                'best_competitor_price' => is_array($reading['best_competitor'] ?? null) ? ($reading['best_competitor']['price'] ?? null) : null,
            ],
            // Only the burn uses the total cost: the other rules keep the ERP minimum as their floor (it already
            // carries the margin of the real cost formula).
            'total_cost' => $stage !== null ? $cost['total_cost'] : null,
            'cost_proven' => $stage !== null && $cost['cost_proven'],
            'in_full' => $stage !== null,
            'full_age_days' => $days,
        ]);
        if (($decision['rule'] ?? null) === 'outside_catalog'
            && !MercadoLivrePricingAutomationService::companyHasOutsideCatalogRule($this->companySettings($company)[0])) {
            $decision['mode'] = 'suggest';
        }
        $itemId = (string) ($reading['item_id'] ?? $pricing->remoteItemId($productId));
        $record = MercadoLivreFullBurn::guard($policyClass::record($decision, $itemId, $now), $cost['break_even']);
        $record['full'] = [
            'in_full' => !empty($range['in_full']),
            'age_days' => $days,
            'stage' => $stage,
            'reference_price' => $reference,
            'cost_proven' => $cost['cost_proven'],
            'total_cost' => $cost['total_cost'],
            'break_even' => $cost['break_even'],
            'burn_ceiling' => MercadoLivreFullBurn::ceiling($burn, $cost),
        ];

        return $record + ['read_at' => $reading['read_at'] ?? null];
    }

    /**
     * Keeps the burn stage the worker processed, so the deadline trigger (MercadoLivreFullBurnRoutine) queues the
     * product again only when the next stage comes; the reference price stays for the whole burn.
     */
    public function rememberBurnStage(int $productId, ?array $policy): void
    {
        $full = is_array($policy['full'] ?? null) ? $policy['full'] : null;
        if ($full === null || empty($full['in_full'])) {
            return; // the Full stock was not in this batch: its burn state stays as it is
        }
        $previous = $this->fullAges->findState($productId);
        if ($full['stage'] === null) {
            if (($previous['stage'] ?? null) !== null) {
                $this->fullAges->storeState($productId, ['stage' => null, 'reference_price' => null, 'processed_at' => date('c')]);
            }
            return;
        }
        $this->fullAges->storeState($productId, [
            'stage' => $full['stage'],
            'reference_price' => $full['reference_price'],
            'age_days' => $full['age_days'],
            'new_minimum' => $policy['new_minimum'] ?? null,
            'processed_at' => date('c'),
        ]);
    }

    /** Effective price automation settings of one product (#72), or null without the products package. @return array<string, mixed>|null */
    public function productSettings(People $company, int $productId): ?array
    {
        if (!class_exists(self::SETTINGS_CLASS)) {
            return null;
        }
        [$companyValue, $overrides] = $this->companySettings($company);
        $settingsClass = self::SETTINGS_CLASS;

        return $settingsClass::resolve($companyValue, $overrides, $productId);
    }

    /** Raw company config and product overrides of the price automation, read once per company. @return array{0: mixed, 1: mixed} */
    public function companySettings(People $company): array
    {
        $settingsClass = self::SETTINGS_CLASS;

        return $this->settings[(int) $company->getId()] ??= [
            $this->configService->getConfig($company, $settingsClass::CONFIG_KEY),
            $this->configService->getConfig($company, $settingsClass::OVERRIDES_KEY),
        ];
    }
}
