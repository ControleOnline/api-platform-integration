<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Read/change of the Mercado Livre price automation (minimum/maximum price) of one listing, for the API and
 * the MCP tools (api-platform-integration#415 / #427). Pure rules stay in MercadoLivrePricingAutomation.
 *
 * Every write reads the automation before, sends only when something changes, reads it again after and logs
 * before/request/after (no tokens). Mercado Livre errors are returned sanitized (code/message only).
 */
final class MercadoLivrePricingAutomationApi
{
    private const ITEM_ID_PATTERN = '/^[A-Z]{3}[0-9]+$/';

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Current automation and the rules Mercado Livre offers for the listing. */
    public function read(People $provider, string $itemId): array
    {
        $itemId = trim($itemId);
        if (!self::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }

        $automation = $this->fetchAutomation($provider, $itemId);
        if ($automation['error'] !== null) {
            return ['item_id' => $itemId] + $automation['error'];
        }
        $rules = $this->client->sendPricingAutomation('GET', $itemId, '/rules', null, $provider);
        $rulesBody = $rules['status'] >= 200 && $rules['status'] < 300 ? $rules['body'] : null;

        return [
            'success' => true,
            'item_id' => $itemId,
            'has_automation' => $automation['data'] !== null,
            'automation' => self::summary($automation['data']),
            'available_rules' => self::ruleIds($rulesBody),
            'suggested_rule' => MercadoLivrePricingAutomation::pickRule($rulesBody),
            'rules_error' => $rulesBody === null ? ($rules['status'] ?: null) : null,
        ];
    }

    /**
     * Sets the minimum (and maximum) price of the listing automation. Creates the automation when it does not
     * exist yet, updates it otherwise. $maximum null keeps the current maximum when it is above the minimum.
     */
    public function setRange(People $provider, string $itemId, float $minimum, ?float $maximum = null, ?string $ruleId = null): array
    {
        $itemId = trim($itemId);
        if (!self::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }
        if (!is_finite($minimum) || $minimum <= 0) {
            return self::invalid('invalid_min_price', 'min_price deve ser maior que zero.');
        }
        if ($maximum !== null && (!is_finite($maximum) || $maximum <= $minimum)) {
            return self::invalid('invalid_max_price', 'max_price deve ser maior que min_price.');
        }

        $before = $this->fetchAutomation($provider, $itemId);
        if ($before['error'] !== null) {
            return ['item_id' => $itemId] + $before['error'];
        }
        $current = $before['data'];

        $minimum = round($minimum, 2);
        if ($maximum === null) {
            $currentMax = is_array($current) && is_numeric($current['max_price'] ?? null) ? (float) $current['max_price'] : 0.0;
            $maximum = $currentMax > $minimum ? $currentMax : $minimum + 0.01;
        }
        $maximum = round($maximum, 2);

        $rule = $ruleId !== null && trim($ruleId) !== '' ? strtoupper(trim($ruleId)) : MercadoLivrePricingAutomation::currentRule($current);
        if ($rule === null) {
            $rules = $this->client->sendPricingAutomation('GET', $itemId, '/rules', null, $provider);
            $rule = MercadoLivrePricingAutomation::pickRule($rules['status'] >= 200 && $rules['status'] < 300 ? $rules['body'] : null);
        }
        if ($rule === null) {
            return self::invalid('no_rule_available', 'O Mercado Livre não oferece regra de automação de preço para este anúncio; informe rule_id ou use outro anúncio.');
        }

        $request = ['rule_id' => $rule, 'min_price' => $minimum, 'max_price' => $maximum];
        $beforeSummary = self::summary($current);
        if (MercadoLivrePricingAutomation::isInSync($current, $minimum, $maximum) && MercadoLivrePricingAutomation::currentRule($current) === $rule) {
            $this->log('unchanged', $provider, $itemId, $beforeSummary, $request, $beforeSummary);

            return ['success' => true, 'item_id' => $itemId, 'changed' => false, 'before' => $beforeSummary, 'after' => $beforeSummary];
        }

        $method = $current === null ? 'POST' : 'PUT';
        $result = $this->client->sendPricingAutomation($method, $itemId, '/automation', $request, $provider);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            $this->log('failed', $provider, $itemId, $beforeSummary, $request, null, $result['status']);

            return ['item_id' => $itemId, 'before' => $beforeSummary, 'request' => $request]
                + MercadoLivreListingService::sanitizeError($result['status'], $result['body'], 'set_pricing_automation');
        }

        $after = $this->fetchAutomation($provider, $itemId);
        $afterSummary = $after['error'] === null ? self::summary($after['data']) : self::summary($result['body']);
        $this->log('changed', $provider, $itemId, $beforeSummary, $request, $afterSummary);

        return ['success' => true, 'item_id' => $itemId, 'changed' => true, 'method' => $method, 'before' => $beforeSummary, 'after' => $afterSummary];
    }

    /**
     * Removes the listing automation (DELETE /pricing-automation/items/{id}/automation). PAUSED is a state Mercado
     * Livre sets on its own (promotion, competitors, inactive item), so removing is the only manual stop action.
     * A listing without automation is answered as unchanged and nothing is sent.
     */
    public function remove(People $provider, string $itemId): array
    {
        $itemId = trim($itemId);
        if (!self::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }

        $before = $this->fetchAutomation($provider, $itemId);
        if ($before['error'] !== null) {
            return ['item_id' => $itemId] + $before['error'];
        }
        $request = ['action' => 'delete'];
        $beforeSummary = self::summary($before['data']);
        if ($beforeSummary === null) {
            $this->log('unchanged', $provider, $itemId, null, $request, null);

            return ['success' => true, 'item_id' => $itemId, 'changed' => false, 'before' => null, 'after' => null];
        }

        $result = $this->client->sendPricingAutomation('DELETE', $itemId, '/automation', null, $provider);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            $this->log('failed', $provider, $itemId, $beforeSummary, $request, null, $result['status']);

            return ['item_id' => $itemId, 'before' => $beforeSummary]
                + MercadoLivreListingService::sanitizeError($result['status'], $result['body'], 'delete_pricing_automation');
        }

        $after = $this->fetchAutomation($provider, $itemId);
        $afterSummary = $after['error'] === null ? self::summary($after['data']) : null;
        $this->log('removed', $provider, $itemId, $beforeSummary, $request, $afterSummary);

        return ['success' => true, 'item_id' => $itemId, 'changed' => true, 'method' => 'DELETE', 'before' => $beforeSummary, 'after' => $afterSummary];
    }

    public static function validItemId(string $itemId): bool
    {
        return preg_match(self::ITEM_ID_PATTERN, $itemId) === 1;
    }

    /** @return array{data: ?array, error: ?array} 404 means "no automation yet" */
    private function fetchAutomation(People $provider, string $itemId): array
    {
        $result = $this->client->sendPricingAutomation('GET', $itemId, '/automation', null, $provider);
        if ($result['status'] >= 200 && $result['status'] < 300) {
            return ['data' => $result['body'] !== [] ? $result['body'] : null, 'error' => null];
        }
        if ($result['status'] === 404) {
            return ['data' => null, 'error' => null];
        }

        return ['data' => null, 'error' => MercadoLivreListingService::sanitizeError($result['status'], $result['body'], 'get_pricing_automation')];
    }

    /** @return array{rule_id: ?string, min_price: ?float, max_price: ?float, status: ?string}|null */
    private static function summary(?array $automation): ?array
    {
        if ($automation === null || $automation === []) {
            return null;
        }

        return [
            'rule_id' => MercadoLivrePricingAutomation::currentRule($automation) ?? (isset($automation['rule_id']) ? strtoupper((string) $automation['rule_id']) : null),
            'min_price' => is_numeric($automation['min_price'] ?? null) ? round((float) $automation['min_price'], 2) : null,
            'max_price' => is_numeric($automation['max_price'] ?? null) ? round((float) $automation['max_price'], 2) : null,
            'status' => isset($automation['status']) ? (string) $automation['status'] : null,
        ];
    }

    /** @return list<string> */
    private static function ruleIds(?array $rulesBody): array
    {
        $ids = [];
        foreach ((array) ($rulesBody['rules'] ?? []) as $rule) {
            $id = strtoupper(trim((string) (is_array($rule) ? ($rule['rule_id'] ?? '') : $rule)));
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    private function log(string $outcome, People $provider, string $itemId, ?array $before, array $request, ?array $after, ?int $httpStatus = null): void
    {
        $this->logger?->info('Mercado Livre pricing automation ' . $outcome, [
            'company_id' => $provider->getId(),
            'item_id' => $itemId,
            'before' => $before,
            'request' => $request,
            'after' => $after,
            'http_status' => $httpStatus,
        ]);
    }
}
