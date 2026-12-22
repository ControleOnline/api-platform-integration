<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Seller promotions of Mercado Livre for the API and the MCP tools (api-platform-integration#429, epic #415).
 *
 * Official endpoints (developers.mercadolivre.com.br, "Gerenciar promoções" and the campaign pages; all with app_version=v2):
 * - GET    /seller-promotions/users/{user_id}                                   promotions/campaigns of the seller;
 * - GET    /seller-promotions/promotions/{id}?promotion_type=                   promotion detail;
 * - GET    /seller-promotions/promotions/{id}/items?promotion_type=&status=...  items of a promotion (status=candidate: eligible);
 * - GET    /seller-promotions/items/{item_id}                                   promotions of a listing, with reference/credibility prices;
 * - POST   /seller-promotions/items/{item_id}                                   join (DEAL, SELLER_CAMPAIGN) / individual discount (PRICE_DISCOUNT);
 * - DELETE /seller-promotions/items/{item_id}?promotion_type=&promotion_id=     leave;
 * - POST   /seller-promotions/promotions                                        manual SELLER_CAMPAIGN (exception).
 *
 * Reading changes nothing. Every write reads before, validates (credible price, 5%-80%, max 14 days), sends,
 * reads after and logs before/request/after (no tokens). The listing base price is never changed.
 */
final class MercadoLivrePromotionsApi
{
    private const ROOT = '/seller-promotions';

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function listPromotions(People $provider, string $sellerId): array
    {
        $sellerId = trim($sellerId);
        if (preg_match('/^\d+$/', $sellerId) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $result = $this->send('GET', '/users/' . $sellerId, [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_promotions');
        }
        $promotions = array_map(MercadoLivrePromotions::normalizePromotion(...), MercadoLivrePromotions::rows($result['body']));
        $summary = ['total' => count($promotions)];
        foreach ($promotions as $promotion) {
            $key = ($promotion['type'] ?? 'unknown') . ':' . ($promotion['status'] ?? 'unknown');
            $summary[$key] = ($summary[$key] ?? 0) + 1;
        }

        return ['success' => true, 'promotions' => $promotions, 'summary' => $summary, 'paging' => $result['body']['paging'] ?? null];
    }

    /**
     * Promotion detail and, optionally, its items (status=candidate lists the eligible ones).
     *
     * @return array<string, mixed>
     */
    public function getPromotion(People $provider, string $promotionId, string $type, bool $withItems = true, ?string $status = null, ?string $itemId = null, int $limit = 50, ?string $searchAfter = null): array
    {
        $promotionId = trim($promotionId);
        $type = strtoupper(trim($type));
        if (!MercadoLivrePromotions::validPromotionId($promotionId)) {
            return self::invalid('invalid_promotion_id', 'promotion_id inválido.');
        }
        if (!MercadoLivrePromotions::validType($type)) {
            return self::invalid('invalid_promotion_type', 'promotion_type inválido.');
        }
        $detail = $this->send('GET', '/promotions/' . rawurlencode($promotionId), ['promotion_type' => $type], null, $provider);
        if (!$detail['ok']) {
            return $this->failure($detail, 'get_promotion');
        }
        $out = ['success' => true, 'promotion' => MercadoLivrePromotions::normalizePromotion($detail['body'])];
        if (!$withItems) {
            return $out;
        }

        $query = ['promotion_type' => $type, 'limit' => max(1, min(50, $limit))];
        if ($status !== null && $status !== '') {
            if (preg_match('/^[a-z_]{3,30}$/', $status) !== 1) {
                return self::invalid('invalid_status', 'status inválido.');
            }
            $query['status'] = $status;
        }
        if ($itemId !== null && $itemId !== '') {
            $itemId = strtoupper(trim($itemId));
            if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
                return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
            }
            $query['item_id'] = $itemId;
        }
        if ($searchAfter !== null && $searchAfter !== '') {
            if (preg_match('/^[A-Za-z0-9_=-]{1,600}$/', $searchAfter) !== 1) {
                return self::invalid('invalid_search_after', 'search_after inválido.');
            }
            $query['search_after'] = $searchAfter;
        }
        $items = $this->send('GET', '/promotions/' . rawurlencode($promotionId) . '/items', $query, null, $provider);
        if (!$items['ok']) {
            return $this->failure($items, 'get_promotion_items') + ['promotion' => $out['promotion']];
        }
        $rows = array_map(MercadoLivrePromotions::normalizeItemPromotion(...), MercadoLivrePromotions::rows($items['body']));
        $out['items'] = $rows;
        $out['eligible_count'] = count(array_filter($rows, static fn (array $r): bool => $r['can_join']));
        $out['paging'] = $items['body']['paging'] ?? null;

        return $out;
    }

    /** Promotions of one listing with the reference price and the credibility range of each. @return array<string, mixed> */
    public function getItemPromotions(People $provider, string $itemId): array
    {
        $itemId = strtoupper(trim($itemId));
        if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }
        $read = $this->readItem($provider, $itemId);
        if (isset($read['error'])) {
            return $read;
        }
        $entries = $read['entries'];

        return [
            'success' => true,
            'item_id' => $itemId,
            'promotions' => $entries,
            'summary' => [
                'total' => count($entries),
                'can_join' => count(array_filter($entries, static fn (array $e): bool => $e['can_join'])),
                'active' => count(array_filter($entries, static fn (array $e): bool => ($e['status'] ?? null) === 'started')),
            ],
        ];
    }

    /**
     * Joins a promotion by price (DEAL / SELLER_CAMPAIGN with promotion_id) or offers an individual discount (PRICE_DISCOUNT).
     *
     * @param array<string, mixed> $input promotion_type, promotion_id, deal_price, top_deal_price, start_date, finish_date
     * @return array<string, mixed>
     */
    public function join(People $provider, string $itemId, array $input): array
    {
        $itemId = strtoupper(trim($itemId));
        if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }
        $before = $this->readItem($provider, $itemId);
        if (isset($before['error'])) {
            return $before;
        }
        $check = MercadoLivrePromotions::validateJoin($input, $before['entries'], $before['item_price'], $this->now());
        if (!$check['ok']) {
            $this->log('join', 'refused', $provider, $itemId, $before['entries'], $input, null, null, $check['error']);

            return ['success' => false, 'item_id' => $itemId, 'changed' => false, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before['entries']];
        }
        $request = $check['request'];
        $result = $this->send('POST', '/items/' . rawurlencode($itemId), [], $request, $provider);
        if (!$result['ok']) {
            $this->log('join', 'failed', $provider, $itemId, $before['entries'], $request, null, $result['status']);

            return ['item_id' => $itemId, 'changed' => false, 'before' => $before['entries'], 'request' => $request] + $this->failure($result, 'join_promotion');
        }
        $after = $this->readItem($provider, $itemId);
        $afterEntries = isset($after['error']) ? null : $after['entries'];
        $this->log('join', 'changed', $provider, $itemId, $before['entries'], $request, $afterEntries);

        return [
            'success' => true,
            'item_id' => $itemId,
            'changed' => true,
            'discount_percent' => $check['discount_percent'],
            'price' => isset($result['body']['price']) ? (float) $result['body']['price'] : null,
            'original_price' => isset($result['body']['original_price']) ? (float) $result['body']['original_price'] : null,
            'before' => $before['entries'],
            'after' => $afterEntries,
        ];
    }

    /** Leaves one promotion (DEAL / SELLER_CAMPAIGN with promotion_id, or the individual discount). @return array<string, mixed> */
    public function leave(People $provider, string $itemId, string $type, ?string $promotionId = null): array
    {
        $itemId = strtoupper(trim($itemId));
        if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
            return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
        }
        $before = $this->readItem($provider, $itemId);
        if (isset($before['error'])) {
            return $before;
        }
        $check = MercadoLivrePromotions::validateLeave($type, $promotionId, $before['entries']);
        if (!$check['ok']) {
            $this->log('leave', 'refused', $provider, $itemId, $before['entries'], ['promotion_type' => $type, 'promotion_id' => $promotionId], null, null, $check['error']);

            return ['success' => false, 'item_id' => $itemId, 'changed' => false, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before['entries']];
        }
        $request = $check['request'];
        $result = $this->send('DELETE', '/items/' . rawurlencode($itemId), $request, null, $provider);
        if (!$result['ok']) {
            $this->log('leave', 'failed', $provider, $itemId, $before['entries'], $request, null, $result['status']);

            return ['item_id' => $itemId, 'changed' => false, 'before' => $before['entries'], 'request' => $request] + $this->failure($result, 'leave_promotion');
        }
        $after = $this->readItem($provider, $itemId);
        $afterEntries = isset($after['error']) ? null : $after['entries'];
        $this->log('leave', 'changed', $provider, $itemId, $before['entries'], $request, $afterEntries);

        return ['success' => true, 'item_id' => $itemId, 'changed' => true, 'before' => $before['entries'], 'after' => $afterEntries];
    }

    /**
     * Manual seller campaign (exception: campaigns come from Mercado Livre invitations by default).
     *
     * @return array<string, mixed>
     */
    public function createCampaign(People $provider, string $sellerId, string $name, mixed $startDate, mixed $finishDate): array
    {
        $check = MercadoLivrePromotions::validateCampaign($name, $startDate, $finishDate, $this->now());
        if (!$check['ok']) {
            return ['success' => false, 'changed' => false, 'error' => $check['error'], 'message' => $check['message']];
        }
        $request = $check['request'];
        $before = $this->listPromotions($provider, $sellerId);
        if (empty($before['success'])) {
            return $before;
        }
        foreach ($before['promotions'] as $promotion) {
            if (mb_strtolower((string) ($promotion['name'] ?? '')) === mb_strtolower($request['name']) && ($promotion['type'] ?? null) === 'SELLER_CAMPAIGN') {
                $this->log('create_campaign', 'refused', $provider, null, $before['promotions'], $request, null, null, 'duplicate_name');

                return ['success' => false, 'changed' => false, 'error' => 'duplicate_name', 'message' => 'Já existe uma campanha do vendedor com esse nome.', 'existing' => $promotion];
            }
        }
        $result = $this->send('POST', '/promotions', [], $request, $provider);
        if (!$result['ok']) {
            $this->log('create_campaign', 'failed', $provider, null, $before['promotions'], $request, null, $result['status']);

            return ['changed' => false, 'request' => $request] + $this->failure($result, 'create_campaign');
        }
        $created = MercadoLivrePromotions::normalizePromotion($result['body']);
        $after = isset($created['id']) ? $this->getPromotion($provider, $created['id'], 'SELLER_CAMPAIGN', false) : [];
        $this->log('create_campaign', 'changed', $provider, null, $before['promotions'], $request, [$after['promotion'] ?? $created]);

        return ['success' => true, 'changed' => true, 'campaign' => $created, 'before' => ['promotions_total' => $before['summary']['total']], 'after' => $after['promotion'] ?? $created];
    }

    /** @return array{entries: list<array<string, mixed>>, item_price: ?float}|array<string, mixed> */
    private function readItem(People $provider, string $itemId): array
    {
        $result = $this->send('GET', '/items/' . rawurlencode($itemId), [], null, $provider);
        if (!$result['ok']) {
            return ['item_id' => $itemId] + $this->failure($result, 'get_item_promotions');
        }
        $entries = array_map(MercadoLivrePromotions::normalizeItemPromotion(...), MercadoLivrePromotions::rows($result['body']));
        $price = null;
        if (!array_is_list($result['body']) && isset($result['body']['price']) && is_numeric($result['body']['price'])) {
            $price = (float) $result['body']['price'];
        }
        if ($price === null) {
            foreach ($entries as $entry) {
                if (isset($entry['original_price'])) {
                    $price = $entry['original_price'];
                    break;
                }
            }
        }
        if ($price === null && $entries === []) {
            $item = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId), [], $provider);
            $price = is_array($item) && isset($item['price']) && is_numeric($item['price']) ? (float) $item['price'] : null;
        }

        return ['entries' => $entries, 'item_price' => $price];
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function send(string $method, string $path, array $query, ?array $json, People $provider): array
    {
        $response = $this->client->sendSellerPromotions($method, self::ROOT . $path, $query, $json, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre promotions failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    /** @param list<array<string, mixed>>|null $before @param list<array<string, mixed>>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $itemId, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre promotion ' . $operation . ' ' . $outcome, [
            'company_id' => $provider->getId(),
            'item_id' => $itemId,
            'before' => $before,
            'request' => $request,
            'after' => $after,
            'http_status' => $httpStatus,
            'reason' => $reason,
        ]);
    }
}
