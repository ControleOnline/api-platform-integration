<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sends the price range calculated by the ERP for each stock (product_inventory.minimum_price/maximum_price,
 * api-platform-products#27) to the Mercado Livre listing as its pricing automation
 * (api-platform-integration#167). Only stocks with auto_manage_price on that sell on Mercado Livre (linked to a
 * "mercadolivre" showcase, or the Full warehouse). Result and pushed range are kept in the product extra data
 * ("pricing_automation_*"), so errors are visible and unchanged ranges are not sent again.
 */
class MercadoLivrePricingAutomationService
{
    private const CONTEXT = 'MercadoLivre';
    private const ACCESS_TOKEN_CONFIG = 'mercado-livre-access-token';
    /** Company switch of the price part of the auto management (api-platform-products#41); default on. */
    public const PRICE_ENABLED_CONFIG = 'auto-manage-price-enabled';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ExtraDataService $extraDataService,
        private readonly ConfigService $configService,
        // Injected so its constructor installs the token refresher on the shared client.
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    /**
     * @param list<int>|null $productInventoryIds null = every eligible stock of the company
     * @return array{pushed: int, unchanged: int, failed: int, skipped: int, results: list<array<string, mixed>>}
     */
    public function syncCompany(People $company, ?array $productInventoryIds = null, int $limit = 200): array
    {
        $summary = ['pushed' => 0, 'unchanged' => 0, 'failed' => 0, 'skipped' => 0, 'results' => []];
        if (trim((string) ($this->configService->getConfig($company, self::ACCESS_TOKEN_CONFIG) ?? '')) === '') {
            $summary['skipped_reason'] = 'not_connected';
            return $summary;
        }
        if (!self::priceEnabled($this->configService->getConfig($company, self::PRICE_ENABLED_CONFIG))) {
            $summary['skipped_reason'] = 'price_disabled';
            return $summary;
        }

        foreach ($this->eligibleRanges($company, $productInventoryIds) as $productId => $range) {
            if ($limit-- <= 0) {
                break;
            }
            $result = $this->pushProduct($company, $productId, $range['minimum'], $range['maximum']);
            $summary[$result['status']] = ($summary[$result['status']] ?? 0) + 1;
            $summary['results'][] = $result;
        }

        return $summary;
    }

    /** @return array<int, array{minimum: float, maximum: float}> one range per product (highest floor wins) */
    private function eligibleRanges(People $company, ?array $productInventoryIds): array
    {
        $sql = "SELECT pi.id, pi.product_id, pi.minimum_price, pi.maximum_price
                FROM product_inventory pi
                INNER JOIN product p ON p.id = pi.product_id
                INNER JOIN inventory i ON i.id = pi.inventory_id
                WHERE p.company_id = ? AND pi.auto_manage_price = 1 AND pi.minimum_price > 0
                  AND (i.type = 'fulfillment' OR EXISTS (
                        SELECT 1 FROM product_showcase_inventory psi INNER JOIN product_showcase ps ON ps.id = psi.product_showcase_id
                        WHERE psi.inventory_id = i.id AND ps.integration_key = 'mercadolivre'))";
        $params = [(int) $company->getId()];
        if ($productInventoryIds !== null) {
            $ids = array_values(array_filter(array_map('intval', $productInventoryIds)));
            if ($ids === []) {
                return [];
            }
            $sql .= ' AND pi.id IN (' . implode(',', $ids) . ')';
        }

        $ranges = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative($sql, $params) as $row) {
            $productId = (int) $row['product_id'];
            $minimum = (float) $row['minimum_price'];
            $maximum = max($minimum, (float) $row['maximum_price']);
            if (!isset($ranges[$productId]) || $minimum > $ranges[$productId]['minimum']) {
                $ranges[$productId] = ['minimum' => $minimum, 'maximum' => $maximum];
            }
        }

        return $ranges;
    }

    private function pushProduct(People $company, int $productId, float $minimum, float $maximum): array
    {
        $itemId = $this->remoteItemId($productId);
        $result = ['product_id' => $productId, 'item_id' => $itemId, 'min_price' => $minimum, 'max_price' => $maximum];
        if ($itemId === '') {
            return $result + ['status' => 'skipped', 'error' => 'missing_item_id'];
        }

        $path = '/pricing-automation/items/' . rawurlencode($itemId) . '/automation';
        $current = $this->client->requestApi('GET', $path, [], $company);
        if (MercadoLivrePricingAutomation::isInSync($current, $minimum, $maximum)) {
            $this->remember($productId, 'unchanged', null, $minimum, $maximum);
            return $result + ['status' => 'unchanged'];
        }

        $rule = MercadoLivrePricingAutomation::currentRule($current);
        $response = null;
        if ($rule !== null) {
            $response = $this->client->requestApi('PUT', $path, ['json' => MercadoLivrePricingAutomation::payload($rule, $minimum, $maximum)], $company);
        } else {
            $rule = MercadoLivrePricingAutomation::pickRule(
                $this->client->requestApi('GET', '/pricing-automation/items/' . rawurlencode($itemId) . '/rules', [], $company)
            );
            $payload = MercadoLivrePricingAutomation::payload($rule, $minimum, $maximum);
            if ($payload !== null) {
                $response = $this->client->requestApi('POST', $path, ['json' => $payload], $company)
                    // Already created between the GET and the POST: update it instead.
                    ?? $this->client->requestApi('PUT', $path, ['json' => $payload], $company);
            }
        }

        if (!is_array($response) || ($response['_request_failed'] ?? false)) {
            $error = $rule === null ? 'item_not_automatizable' : 'api_error';
            $this->remember($productId, 'failed', $error, $minimum, $maximum);
            return $result + ['status' => 'failed', 'error' => $error];
        }

        $this->remember($productId, 'pushed', null, $minimum, $maximum);
        return $result + ['status' => 'pushed', 'rule_id' => $rule, 'automation_status' => $response['status'] ?? null];
    }

    private function remoteItemId(int $productId): string
    {
        foreach (['id', 'code'] as $field) {
            $value = trim((string) ($this->extraDataService->getExtraDataValue(self::CONTEXT, 'Product', $productId, $field) ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function remember(int $productId, string $status, ?string $error, float $minimum, float $maximum): void
    {
        $values = [
            'pricing_automation_status' => $status,
            'pricing_automation_error' => $error ?? '',
            'pricing_automation_at' => date('c'),
            'pricing_automation_min' => number_format($minimum, 2, '.', ''),
            'pricing_automation_max' => number_format($maximum, 2, '.', ''),
        ];
        foreach ($values as $field => $value) {
            $this->extraDataService->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, $field, $value, 'text', 'mercadolivre');
        }
    }

    /** Missing or empty = on; 0, false, off or no = off. */
    public static function priceEnabled(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }
        $value = strtolower(trim((string) (is_bool($value) ? ($value ? '1' : '0') : $value), "\" \t\n"));

        return $value === '' || !in_array($value, ['0', 'false', 'off', 'no'], true);
    }
}
