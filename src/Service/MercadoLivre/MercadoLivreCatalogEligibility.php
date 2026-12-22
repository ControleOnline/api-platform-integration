<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules over the Mercado Livre catalog eligibility answer (GET /items/{id}/catalog_listing_eligibility and
 * GET /multiget/catalog_listing_eligibility), api-platform-integration#428.
 *
 * Statuses documented by Mercado Livre: READY_FOR_OPTIN, ALREADY_OPTED_IN, CLOSED, PRODUCT_INACTIVE, NOT_ELIGIBLE,
 * COMPETING. A listing without variations answers at the first level; with variations each one has its own status.
 * Anything missing or unknown is "unknown": never reported as eligible.
 */
final class MercadoLivreCatalogEligibility
{
    public const READY = 'READY_FOR_OPTIN';
    public const KNOWN = ['READY_FOR_OPTIN', 'ALREADY_OPTED_IN', 'CLOSED', 'PRODUCT_INACTIVE', 'NOT_ELIGIBLE', 'COMPETING'];
    /** Which status represents the listing when its variations differ: the most useful for the seller first. */
    private const PRIORITY = ['READY_FOR_OPTIN', 'COMPETING', 'ALREADY_OPTED_IN', 'PRODUCT_INACTIVE', 'NOT_ELIGIBLE', 'CLOSED'];

    public static function status(mixed $value): string
    {
        $status = is_string($value) ? strtoupper(trim($value)) : '';

        return in_array($status, self::KNOWN, true) ? $status : 'unknown';
    }

    /**
     * @param array<string, mixed>|null $body answer of Mercado Livre for one listing
     * @return array<string, mixed>
     */
    public static function normalize(?array $body, string $itemId): array
    {
        $variations = [];
        foreach ((array) ($body['variations'] ?? []) as $variation) {
            if (!is_array($variation)) {
                continue;
            }
            $variations[] = [
                'variation_id' => isset($variation['id']) && is_numeric($variation['id']) ? (int) $variation['id'] : null,
                'status' => self::status($variation['status'] ?? null),
                'buy_box_eligible' => is_bool($variation['buy_box_eligible'] ?? null) ? $variation['buy_box_eligible'] : null,
            ];
        }

        $itemStatus = self::status($body['status'] ?? null);
        $statuses = $variations === [] ? [$itemStatus] : array_column($variations, 'status');
        $overall = 'unknown';
        foreach (self::PRIORITY as $candidate) {
            if (in_array($candidate, $statuses, true)) {
                $overall = $candidate;
                break;
            }
        }

        $ready = array_values(array_filter($variations, static fn (array $v): bool => $v['status'] === self::READY));

        return [
            'item_id' => (string) ($body['id'] ?? $itemId),
            'site_id' => isset($body['site_id']) ? (string) $body['site_id'] : null,
            'domain_id' => isset($body['domain_id']) ? (string) $body['domain_id'] : null,
            'status' => $overall,
            'eligible_for_optin' => $variations === [] ? $itemStatus === self::READY : $ready !== [],
            'buy_box_eligible' => is_bool($body['buy_box_eligible'] ?? null) ? $body['buy_box_eligible'] : null,
            'reason' => isset($body['reason']) && is_scalar($body['reason']) ? (string) $body['reason'] : null,
            'has_variations' => $variations !== [],
            'variations' => $variations,
            'ready_variation_ids' => array_column($ready, 'variation_id'),
        ];
    }

    /**
     * Whether $variationId (null = the listing itself) can be opted in now, and why not.
     *
     * @param array<string, mixed> $normalized result of normalize()
     * @return array{ok: bool, error?: string, message?: string}
     */
    public static function canOptIn(array $normalized, ?int $variationId): array
    {
        if ($normalized['has_variations']) {
            if ($variationId === null) {
                return ['ok' => false, 'error' => 'variation_required', 'message' => 'O anúncio tem variações: informe variation_id (uma por vez). Prontas: ' . implode(', ', $normalized['ready_variation_ids'] ?: ['nenhuma']) . '.'];
            }
            foreach ($normalized['variations'] as $variation) {
                if ($variation['variation_id'] === $variationId) {
                    return $variation['status'] === self::READY
                        ? ['ok' => true]
                        : ['ok' => false, 'error' => 'not_ready_for_optin', 'message' => 'A variação está com status ' . $variation['status'] . ', não READY_FOR_OPTIN.'];
                }
            }

            return ['ok' => false, 'error' => 'unknown_variation', 'message' => 'variation_id não pertence ao anúncio.'];
        }
        if ($variationId !== null) {
            return ['ok' => false, 'error' => 'unknown_variation', 'message' => 'O anúncio não tem variações; não envie variation_id.'];
        }

        return $normalized['status'] === self::READY
            ? ['ok' => true]
            : ['ok' => false, 'error' => 'not_ready_for_optin', 'message' => 'O anúncio está com status ' . $normalized['status'] . ', não READY_FOR_OPTIN.'];
    }
}
