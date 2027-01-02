<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\ExtraDataService;

/**
 * Promotion step of the single price routine (api-platform-integration#767, settings `promotions` of
 * api-platform-products#72). Split from MercadoLivrePricingAutomationService. It only writes to Mercado Livre when the
 * company saved its own promotions.pilot = on (like the outside catalog raise); with the default it is a suggestion
 * kept in the product extra data (pricing_promotion).
 */
class MercadoLivrePromotionStep
{
    private const CONTEXT = 'MercadoLivre';

    public function __construct(
        private readonly ExtraDataService $extraDataService,
        private readonly MercadoLivrePromotionsApi $promotions,
        private readonly MercadoLivrePricingPolicyStep $policyStep,
    ) {}

    /**
     * Never joins below the minimum just pushed nor the break-even of the total cost.
     *
     * @return array<string, mixed>|null
     */
    public function run(People $company, int $productId, string $itemId, float $minimum, ?array $policy, bool $dryRun): ?array
    {
        $settings = $this->policyStep->productSettings($company, $productId);
        if ($settings === null || empty($settings['enabled']) || empty($settings['promotions']['pilot'])) {
            return null;
        }
        $breakEven = is_array($policy['full'] ?? null) && is_numeric($policy['full']['break_even'] ?? null) ? (float) $policy['full']['break_even'] : 0.0;
        $floor = max($minimum, $breakEven);
        $burnTarget = ($policy['rule'] ?? null) === 'full_burn' && is_numeric($policy['new_minimum'] ?? null) ? (float) $policy['new_minimum'] : null;

        $read = $this->promotions->getItemPromotions($company, $itemId);
        if (empty($read['success'])) {
            $plan = ['action' => 'none', 'reason' => 'read_failed', 'error' => $read['error'] ?? null];
        } else {
            $plan = MercadoLivrePromotionPilot::plan($settings['promotions'], (array) $read['promotions'], $floor, $burnTarget, null, new \DateTimeImmutable());
        }
        [$companyValue, $overrides] = $this->policyStep->companySettings($company);
        $plan['mode'] = self::companyHasPromotionPilot($companyValue, $overrides, $productId) ? 'apply' : 'suggest';
        if (!$dryRun && $plan['mode'] === 'apply' && $plan['action'] === 'join') {
            $sent = $this->promotions->join($company, $itemId, $plan['request']);
            $plan['result'] = !empty($sent['success']) ? 'joined' : 'failed';
            $plan['error'] = $sent['error'] ?? null;
            $plan['after'] = $sent['after'] ?? null;
        } elseif (!$dryRun && $plan['mode'] === 'apply' && $plan['action'] === 'leave') {
            $sent = $this->promotions->leave($company, $itemId, (string) $plan['promotion_type'], $plan['promotion_id'] ?? null);
            $plan['result'] = !empty($sent['success']) ? 'left' : 'failed';
            $plan['error'] = $sent['error'] ?? null;
        }
        if (!$dryRun) {
            $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'pricing_promotion',
                json_encode($plan + ['item_id' => $itemId, 'at' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'text', 'mercadolivre');
        }

        return $plan;
    }

    /** True when the company config (or the product override) saved promotions.pilot = on explicitly (#767). */
    public static function companyHasPromotionPilot(mixed $companyValue, mixed $overridesValue = null, ?int $productId = null): bool
    {
        $decode = static fn (mixed $v): array => is_array($v) ? $v : (is_string($v) && $v !== '' && is_array($d = json_decode($v, true)) ? $d : []);
        $override = $productId !== null ? ($decode($overridesValue)[(string) $productId]['promotions']['pilot'] ?? null) : null;
        $value = $override ?? ($decode($companyValue)['promotions']['pilot'] ?? null);

        return $value === true || in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'true', 'on', 'yes', 'sim'], true);
    }
}
