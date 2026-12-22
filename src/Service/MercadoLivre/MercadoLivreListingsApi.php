<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Listing content, quality and compliance of Mercado Livre for the API and the MCP tools (api-platform-integration#435,
 * epic #415): variations, pictures, attributes, quality ("performance"), infractions/moderation, listing type, visits and
 * batch reads. Nothing is stored (no table) and nothing is asynchronous: every call goes live to Mercado Livre. Listing
 * creation, generic updates, description, status, clips, price automation, price-to-win, catalog and Full stock already
 * exist (MercadoLivreListingService and siblings) and are not repeated here.
 *
 * Official endpoints (developers.mercadolivre.com.br "Variações", "Trabalhar com imagens", "Qualidade das publicações",
 * "Gerenciar moderações", "Tipos de publicação", "Recurso de visitas"):
 * - GET /items/{id}?include_attributes=all, GET /items?ids=A,B (up to 20), GET /categories/{id}/attributes;
 * - POST /items/{id}/variations, PUT /items/{id} {variations: [{id, price|available_quantity|picture_ids|seller_custom_field}]}
 *   (a variation whose id is omitted from the list is DELETED by Mercado Livre: every id is always sent), DELETE /items/{id}/variations/{vid};
 * - POST /items/{id}/pictures {source|id}, PUT /items/{id} {pictures: [{id}]} (order and removal), GET /categories/{id} (max_pictures_per_item);
 * - PUT /items/{id} {attributes: [{id, value_id|value_name}]};
 * - GET /item/{id}/performance (replaces /health), GET /moderations/infractions/{user_id}, GET /moderations/last_moderation/{id}-ITM;
 * - GET /items/{id}/available_listing_types|available_upgrades|available_downgrades, POST /items/{id}/listing_type {id};
 * - GET /items/{id}/visits/time_window?last=&unit=day&ending=, GET /visits/items?ids=.
 *
 * Every write reads the listing before, validates conservatively, reads it after, answers before/after and logs
 * before/request/after (no tokens). Last picture, last variation and variation with stock or sales are never removed
 * without the rule below; big price jumps, clearing attributes, removing a variation with stock/sales and changing the
 * listing type need confirm=true. Not offered: uploading picture bytes (only public URLs or an uploaded picture id),
 * converting a listing without variations into one with variations, and the legacy /health API (discontinued by ML).
 */
final class MercadoLivreListingsApi
{
    public const ITEM_ID = '/^[A-Z]{3}[0-9]{6,20}$/';
    private const MAX_BATCH = 20;
    private const MAX_ATTRIBUTES = 30;
    private const MAX_TEXT = 500;
    /** A variation price change above this ratio (up or down) needs confirm=true. */
    private const PRICE_JUMP = 0.5;

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    // ------------------------------------------------------------------ reads

    /** Listing summary with counts of pictures, variations and attributes. @return array<string, mixed> */
    public function getListing(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);

        return isset($found['item']) ? ['success' => true, 'listing' => self::summary($found['item'])] : $found;
    }

    /** @return array<string, mixed> */
    public function getVariations(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $variations = self::variations($found['item']);
        $attributeIds = [];
        foreach ($variations as $v) {
            foreach ($v['attribute_combinations'] as $c) {
                $attributeIds[(string) $c['id']] = true;
            }
        }

        return ['success' => true, 'item_id' => $found['item']['id'], 'has_variations' => $variations !== [], 'varies_by' => array_keys($attributeIds), 'count' => count($variations), 'variations' => $variations,
            'totals' => ['available_quantity' => array_sum(array_column($variations, 'available_quantity')), 'sold_quantity' => array_sum(array_column($variations, 'sold_quantity'))]];
    }

    /** Pictures of the listing in order, with the variations that use each one. @return array<string, mixed> */
    public function getPictures(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $usedBy = [];
        foreach (self::variations($item) as $v) {
            foreach ($v['picture_ids'] as $pid) {
                $usedBy[$pid][] = $v['id'];
            }
        }
        $pictures = [];
        foreach (self::pictures($item) as $i => $p) {
            $pictures[] = $p + ['position' => $i + 1, 'used_by_variations' => $usedBy[$p['id']] ?? []];
        }
        $max = $this->maxPictures((string) ($item['category_id'] ?? ''), $provider);

        return ['success' => true, 'item_id' => $item['id'], 'count' => count($pictures), 'max_pictures' => $max, 'pictures' => $pictures,
            'thumbnail' => isset($item['secure_thumbnail']) ? self::text($item['secure_thumbnail']) : null];
    }

    /** Attributes of the listing and the required ones of its category that are still empty. @return array<string, mixed> */
    public function getAttributes(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $filled = [];
        $attributes = [];
        foreach ((array) ($item['attributes'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['id'])) {
                continue;
            }
            $has = ($a['value_id'] ?? null) !== null || trim((string) ($a['value_name'] ?? '')) !== '';
            if ($has) {
                $filled[(string) $a['id']] = true;
            }
            $attributes[] = ['id' => (string) $a['id'], 'name' => self::text($a['name'] ?? null), 'value_id' => $a['value_id'] ?? null, 'value_name' => self::text($a['value_name'] ?? null)];
        }
        $out = ['success' => true, 'item_id' => $item['id'], 'category_id' => $item['category_id'] ?? null, 'count' => count($attributes), 'attributes' => $attributes, 'missing_required' => null, 'missing_conditionally_required' => null];
        $category = $this->client->getCategoryAttributes((string) ($item['category_id'] ?? ''), $provider);
        if (is_array($category)) {
            $hasVariations = (array) ($item['variations'] ?? []) !== [];
            $missing = [];
            $conditional = [];
            foreach ($category as $def) {
                if (!is_array($def) || !isset($def['id']) || isset($filled[(string) $def['id']])) {
                    continue;
                }
                $tags = (array) ($def['tags'] ?? []);
                $row = ['id' => (string) $def['id'], 'name' => self::text($def['name'] ?? null), 'value_type' => self::text($def['value_type'] ?? null)];
                if (!empty($tags['required'])) {
                    // On a listing with variations the variation attributes live in the variations, not at item level.
                    if ($hasVariations && (!empty($tags['allow_variations']) || !empty($tags['variation_attribute']))) {
                        continue;
                    }
                    $missing[] = $row;
                } elseif (!empty($tags['conditional_required']) || !empty($tags['catalog_required'])) {
                    $conditional[] = $row;
                }
            }
            $out['missing_required'] = $missing;
            $out['missing_conditionally_required'] = $conditional;
        }

        return $out;
    }

    /**
     * Quality of the listing (GET /item/{id}/performance): score, level, buckets and the pending actions.
     *
     * @return array<string, mixed>
     */
    public function getQuality(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $id = (string) $found['item']['id'];
        $result = $this->send('GET', '/item/' . $id . '/performance', [], null, $provider);
        if ($result['status'] === 404) {
            return ['success' => true, 'item_id' => $id, 'available' => false, 'message' => 'O Mercado Livre ainda não calculou a qualidade deste anúncio (inativo, novo ou sem dados).'];
        }
        if (!$result['ok']) {
            return $this->failure($result, 'get_quality');
        }

        return ['success' => true, 'item_id' => $id, 'available' => true] + self::normalizePerformance($result['body']);
    }

    /** Infractions history of the seller (optionally of one listing) as Mercado Livre keeps it. @return array<string, mixed> */
    public function getInfractions(People $provider, string $sellerId, ?string $itemId = null, ?string $since = null, ?string $until = null, int $limit = 20, int $offset = 0): array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $query = ['limit' => max(1, min(20, $limit)), 'offset' => max(0, min(10000, $offset)), 'language' => 'PT', 'sort' => 'date_created_desc'];
        if ($itemId !== null && $itemId !== '') {
            $itemId = strtoupper(trim($itemId));
            if (preg_match(self::ITEM_ID, $itemId) !== 1) {
                return self::invalid('invalid_item_id', 'item_id inválido.');
            }
            $query['related_item_id'] = $itemId;
        }
        foreach (['date_created_since' => $since, 'date_created_to' => $until] as $name => $value) {
            if ($value !== null && $value !== '') {
                if (!self::validDate($value)) {
                    return self::invalid('invalid_date', $name . ' inválida; use AAAA-MM-DD.');
                }
                $query[$name] = $value;
            }
        }
        $result = $this->send('GET', '/moderations/infractions/' . trim($sellerId), $query, null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_infractions');
        }
        $rows = [];
        // ML answers `infractions: null` (not []) when nothing matches.
        foreach ((array) ($result['body']['infractions'] ?? []) as $i) {
            if (is_array($i)) {
                $rows[] = array_filter([
                    'id' => self::text($i['id'] ?? null), 'date_created' => self::text($i['date_created'] ?? null), 'related_item_id' => self::text($i['related_item_id'] ?? null),
                    'element_id' => self::text($i['element_id'] ?? null), 'element_type' => self::text($i['element_type'] ?? null), 'filter_subgroup' => self::text($i['filter_subgroup'] ?? $i['subgroup'] ?? null),
                    'reason' => self::text($i['reason'] ?? null), 'remedy' => self::text(strip_tags((string) ($i['remedy'] ?? ''))),
                ], static fn (mixed $v): bool => $v !== null && $v !== '');
            }
        }
        $paging = (array) ($result['body']['paging'] ?? []);

        return ['success' => true, 'infractions' => $rows, 'paging' => ['total' => (int) ($paging['total'] ?? count($rows)), 'limit' => (int) ($paging['limit'] ?? $query['limit']), 'offset' => (int) ($paging['offset'] ?? $query['offset'])]];
    }

    /** Active moderation of the listing (reason and what to fix). @return array<string, mixed> */
    public function getModeration(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $id = (string) $found['item']['id'];
        $result = $this->send('GET', '/moderations/last_moderation/' . $id . '-ITM', [], null, $provider);
        $moderations = [];
        if ($result['status'] !== 404) {
            if (!$result['ok']) {
                return $this->failure($result, 'get_moderation');
            }
            foreach ($result['body'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $wordings = [];
                foreach ((array) ($m['wordings'] ?? []) as $w) {
                    if (is_array($w) && isset($w['type'])) {
                        $wordings[strtolower((string) $w['type'])] = self::text(strip_tags((string) ($w['value'] ?? '')));
                    }
                }
                $evidences = [];
                foreach ((array) ($m['evidences'] ?? []) as $e) {
                    if (is_array($e)) {
                        $evidences[] = ['section' => self::text($e['section_name'] ?? null), 'matched' => self::text($e['text_matched'] ?? null)];
                    }
                }
                $moderations[] = ['name' => self::text($m['name'] ?? null), 'id' => self::text($m['id'] ?? null), 'date_created' => self::text($m['date_created'] ?? null), 'reason' => $wordings['reason'] ?? null, 'remedy' => $wordings['remedy'] ?? null, 'evidences' => $evidences];
            }
        }

        return ['success' => true, 'item_id' => $id, 'status' => $found['item']['status'] ?? null, 'sub_status' => (array) ($found['item']['sub_status'] ?? []), 'moderated' => $moderations !== [], 'moderations' => $moderations];
    }

    /** Current listing type and the ones the listing can move to. @return array<string, mixed> */
    public function getListingTypes(People $provider, string $sellerId, string $itemId): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $id = (string) $item['id'];
        $out = ['success' => true, 'item_id' => $id, 'listing_type_id' => $item['listing_type_id'] ?? null, 'available' => null, 'upgrades' => null, 'downgrades' => null];
        foreach (['available' => 'available_listing_types', 'upgrades' => 'available_upgrades', 'downgrades' => 'available_downgrades'] as $key => $path) {
            $r = $this->send('GET', '/items/' . $id . '/' . $path, [], null, $provider);
            if ($r['ok']) {
                $out[$key] = self::typeRows($r['body']);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function getVisits(People $provider, string $sellerId, string $itemId, int $last = 30, ?string $ending = null): array
    {
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $query = ['last' => max(1, min(150, $last)), 'unit' => 'day'];
        if ($ending !== null && $ending !== '') {
            if (!self::validDate($ending)) {
                return self::invalid('invalid_date', 'ending inválida; use AAAA-MM-DD.');
            }
            $query['ending'] = $ending;
        }
        $id = (string) $found['item']['id'];
        $result = $this->send('GET', '/items/' . $id . '/visits/time_window', $query, null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_visits');
        }
        $days = [];
        foreach ((array) ($result['body']['results'] ?? []) as $d) {
            if (is_array($d)) {
                $days[] = ['date' => self::text($d['date'] ?? null), 'total' => (int) ($d['total'] ?? 0)];
            }
        }
        $total = $this->send('GET', '/visits/items', ['ids' => $id], null, $provider);

        return ['success' => true, 'item_id' => $id, 'date_from' => $result['body']['date_from'] ?? null, 'date_to' => $result['body']['date_to'] ?? null, 'window_days' => $query['last'],
            'window_visits' => (int) ($result['body']['total_visits'] ?? array_sum(array_column($days, 'total'))), 'lifetime_visits' => $total['ok'] && isset($total['body'][$id]) ? (int) $total['body'][$id] : null, 'days' => $days];
    }

    /**
     * Up to 20 listings in one call (GET /items?ids=); optionally with quality and visits. Listings of other sellers
     * answer "not found". @param list<string> $itemIds @param list<string> $include any of quality, visits
     * @return array<string, mixed>
     */
    public function getBatch(People $provider, string $sellerId, array $itemIds, array $include = []): array
    {
        $ids = [];
        foreach ($itemIds as $id) {
            $id = strtoupper(trim((string) $id));
            if (preg_match(self::ITEM_ID, $id) !== 1) {
                return self::invalid('invalid_item_id', 'item_id inválido: ' . self::text($id));
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if ($ids === [] || count($ids) > self::MAX_BATCH) {
            return self::invalid('invalid_item_ids', 'Informe de 1 a ' . self::MAX_BATCH . ' anúncios.');
        }
        $include = array_values(array_unique(array_map('strval', $include)));
        if (array_diff($include, ['quality', 'visits']) !== []) {
            return self::invalid('invalid_include', 'include aceita quality e visits.');
        }
        $result = $this->send('GET', '/items', ['ids' => implode(',', $ids), 'include_attributes' => 'all'], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_batch');
        }
        $byId = [];
        foreach ($result['body'] as $row) {
            $body = is_array($row) ? ($row['body'] ?? null) : null;
            if (is_array($row) && (int) ($row['code'] ?? 0) === 200 && is_array($body) && isset($body['id'])) {
                $byId[(string) $body['id']] = $body;
            }
        }
        $listings = [];
        $notFound = [];
        foreach ($ids as $id) {
            $item = $byId[$id] ?? null;
            if ($item === null || (string) ($item['seller_id'] ?? '') !== trim($sellerId)) {
                $notFound[] = $id;
                continue;
            }
            $row = self::summary($item);
            if (in_array('quality', $include, true)) {
                $q = $this->send('GET', '/item/' . $id . '/performance', [], null, $provider);
                $row['quality'] = $q['ok'] ? array_intersect_key(self::normalizePerformance($q['body']), array_flip(['score', 'level', 'pending_actions_count'])) : null;
            }
            if (in_array('visits', $include, true)) {
                $v = $this->send('GET', '/visits/items', ['ids' => $id], null, $provider);
                $row['lifetime_visits'] = $v['ok'] && isset($v['body'][$id]) ? (int) $v['body'][$id] : null;
            }
            $listings[] = $row;
        }

        return ['success' => true, 'listings' => $listings, 'not_found' => $notFound, 'summary' => ['requested' => count($ids), 'returned' => count($listings), 'by_status' => array_count_values(array_map(static fn (array $l): string => (string) ($l['status'] ?? 'unknown'), $listings))]];
    }

    // ----------------------------------------------------------------- writes

    /** Adds a picture by public URL or by an already uploaded picture id. @return array<string, mixed> */
    public function addPicture(People $provider, string $sellerId, string $itemId, mixed $source = null, mixed $pictureId = null): array
    {
        $hasSource = is_string($source) && trim($source) !== '';
        $hasId = is_string($pictureId) && trim($pictureId) !== '';
        if ($hasSource === $hasId) {
            return self::invalid('invalid_picture', 'Informe source (URL pública da imagem) ou picture_id, só um dos dois.');
        }
        if ($hasSource) {
            $source = trim((string) $source);
            $parts = parse_url($source);
            if (strlen($source) > 1000 || preg_match('/\s/', $source) === 1 || !is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
                return self::invalid('invalid_picture', 'source deve ser uma URL http(s) pública, sem usuário/senha e sem espaços.');
            }
            $body = ['source' => $source];
        } elseif (preg_match('/^[A-Za-z0-9_-]{5,80}$/', trim((string) $pictureId)) === 1) {
            $body = ['id' => trim((string) $pictureId)];
        } else {
            return self::invalid('invalid_picture', 'picture_id inválido.');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        if (($item['status'] ?? '') === 'closed') {
            return self::invalid('item_closed', 'Anúncio finalizado não aceita alterações.');
        }
        $before = self::pictureIds($item);
        if (isset($body['id']) && in_array($body['id'], $before, true)) {
            return self::invalid('picture_already_present', 'Esta imagem já está no anúncio.');
        }
        $max = $this->maxPictures((string) ($item['category_id'] ?? ''), $provider);
        if ($max !== null && count($before) >= $max) {
            return self::invalid('max_pictures_reached', 'A categoria aceita no máximo ' . $max . ' imagens por anúncio.');
        }
        $request = ['picture' => isset($body['source']) ? 'source' : 'id'];

        return $this->write('add_picture', $provider, $item, ['pictures' => $before], $request, fn (): array => $this->send('POST', '/items/' . $item['id'] . '/pictures', [], $body, $provider),
            static fn (array $after): array => ['pictures' => self::pictureIds($after)],
            static fn (array $a): bool => count($a['pictures']) > count($before));
    }

    /** Removes one picture; never the last one nor one that a variation uses. @return array<string, mixed> */
    public function removePicture(People $provider, string $sellerId, string $itemId, mixed $pictureId): array
    {
        if (!is_string($pictureId) || preg_match('/^[A-Za-z0-9_-]{5,80}$/', trim($pictureId)) !== 1) {
            return self::invalid('invalid_picture', 'picture_id inválido.');
        }
        $pictureId = trim($pictureId);
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $ids = self::pictureIds($item);
        if (!in_array($pictureId, $ids, true)) {
            return self::invalid('picture_not_found', 'Esta imagem não está no anúncio.');
        }
        if (count($ids) <= 1) {
            return self::invalid('last_picture', 'Não é permitido remover a última imagem do anúncio.');
        }
        foreach (self::variations($item) as $v) {
            if (in_array($pictureId, $v['picture_ids'], true)) {
                return self::invalid('picture_in_use_by_variation', 'A imagem é usada pela variação ' . $v['id'] . '; troque as imagens da variação antes.');
            }
        }
        $remaining = array_values(array_diff($ids, [$pictureId]));

        return $this->write('remove_picture', $provider, $item, ['pictures' => $ids], ['picture_id' => $pictureId], fn (): array => $this->send('PUT', '/items/' . $item['id'], [], ['pictures' => array_map(static fn (string $id): array => ['id' => $id], $remaining)], $provider),
            static fn (array $after): array => ['pictures' => self::pictureIds($after)],
            static fn (array $a): bool => !in_array($pictureId, $a['pictures'], true));
    }

    /** Reorders the pictures (the first one is the cover); the list must be exactly the current pictures. @param mixed $pictureIds @return array<string, mixed> */
    public function reorderPictures(People $provider, string $sellerId, string $itemId, mixed $pictureIds): array
    {
        if (!is_array($pictureIds) || !array_is_list($pictureIds) || $pictureIds === []) {
            return self::invalid('invalid_picture_ids', 'Informe picture_ids (lista com todas as imagens na nova ordem).');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $ids = self::pictureIds($item);
        $new = array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', $pictureIds);
        $a = $ids;
        $b = $new;
        sort($a);
        sort($b);
        if ($a !== $b) {
            return self::invalid('picture_ids_mismatch', 'A lista deve conter exatamente as imagens atuais, sem repetir nem acrescentar (para isso use adicionar/remover).');
        }
        if ($new === $ids) {
            return ['success' => true, 'changed' => false, 'item_id' => $item['id'], 'message' => 'A ordem já é essa.', 'before' => ['pictures' => $ids], 'after' => ['pictures' => $ids]];
        }

        return $this->write('reorder_pictures', $provider, $item, ['pictures' => $ids], ['order' => $new], fn (): array => $this->send('PUT', '/items/' . $item['id'], [], ['pictures' => array_map(static fn (string $id): array => ['id' => $id], $new)], $provider),
            static fn (array $after): array => ['pictures' => self::pictureIds($after)],
            static fn (array $x): bool => $x['pictures'] === $new);
    }

    /** Adds a variation to a listing that already has variations. @param array<string, mixed> $variation @return array<string, mixed> */
    public function addVariation(People $provider, string $sellerId, string $itemId, array $variation): array
    {
        $combos = self::combinations($variation['attribute_combinations'] ?? null);
        if ($combos === null) {
            return self::invalid('invalid_attribute_combinations', 'attribute_combinations: lista de {id, value_id ou value_name}.');
        }
        $price = $variation['price'] ?? null;
        if ((!is_int($price) && !is_float($price)) || $price <= 0 || $price > 100000000) {
            return self::invalid('invalid_price', 'price deve ser maior que zero.');
        }
        $quantity = $variation['available_quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 0 || $quantity > 999999) {
            return self::invalid('invalid_available_quantity', 'available_quantity deve ser inteiro de 0 a 999999.');
        }
        $pictures = self::idList($variation['picture_ids'] ?? null);
        if ($pictures === null || $pictures === []) {
            return self::invalid('invalid_picture_ids', 'picture_ids: lista com ao menos uma imagem (id de imagem do anúncio ou URL).');
        }
        $sku = $variation['seller_custom_field'] ?? null;
        if ($sku !== null && (!is_string($sku) || mb_strlen(trim($sku)) > 100)) {
            return self::invalid('invalid_seller_custom_field', 'seller_custom_field inválido.');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $existing = self::variations($item);
        if ($existing === []) {
            return self::invalid('item_without_variations', 'O anúncio não tem variações; o Mercado Livre não permite transformá-lo por esta chamada.');
        }
        if (($item['status'] ?? '') === 'closed') {
            return self::invalid('item_closed', 'Anúncio finalizado não aceita alterações.');
        }
        $ids = array_map(static fn (array $c): string => (string) $c['id'], $combos);
        foreach ($existing as $v) {
            $existingIds = array_map(static fn (array $c): string => (string) $c['id'], $v['attribute_combinations']);
            if (array_diff($existingIds, $ids) !== [] || array_diff($ids, $existingIds) !== []) {
                return self::invalid('attribute_mismatch', 'Todas as variações devem usar os mesmos atributos: ' . implode(', ', $existingIds) . '.');
            }
            if (self::sameCombination($v['attribute_combinations'], $combos)) {
                return self::invalid('duplicate_variation', 'Já existe a variação ' . $v['id'] . ' com esta combinação.');
            }
        }
        $body = ['attribute_combinations' => $combos, 'price' => $price, 'available_quantity' => $quantity, 'picture_ids' => $pictures];
        if ($sku !== null && trim($sku) !== '') {
            $body['seller_custom_field'] = trim($sku);
        }
        $beforeIds = array_column($existing, 'id');

        return $this->write('add_variation', $provider, $item, ['variations' => self::variationSnapshot($item)], ['variation' => array_diff_key($body, ['picture_ids' => 1]) + ['pictures' => count($pictures)]],
            fn (): array => $this->send('POST', '/items/' . $item['id'] . '/variations', [], $body, $provider),
            static fn (array $after): array => ['variations' => self::variationSnapshot($after)],
            static fn (array $a): bool => count($a['variations']) > count($beforeIds));
    }

    /**
     * Changes price, stock, pictures or SKU of one variation (the other variations are sent by id only, which keeps
     * them). A price change above 50% needs confirm=true. @param array<string, mixed> $changes @return array<string, mixed>
     */
    public function updateVariation(People $provider, string $sellerId, string $itemId, mixed $variationId, array $changes, bool $confirm = false): array
    {
        $variationId = self::variationId($variationId);
        if ($variationId === null) {
            return self::invalid('invalid_variation_id', 'variation_id inválido.');
        }
        $fields = [];
        if (array_key_exists('price', $changes)) {
            $price = $changes['price'];
            if ((!is_int($price) && !is_float($price)) || $price <= 0 || $price > 100000000) {
                return self::invalid('invalid_price', 'price deve ser maior que zero.');
            }
            $fields['price'] = $price;
        }
        if (array_key_exists('available_quantity', $changes)) {
            $q = $changes['available_quantity'];
            if (!is_int($q) || $q < 0 || $q > 999999) {
                return self::invalid('invalid_available_quantity', 'available_quantity deve ser inteiro de 0 a 999999.');
            }
            $fields['available_quantity'] = $q;
        }
        if (array_key_exists('picture_ids', $changes)) {
            $p = self::idList($changes['picture_ids']);
            if ($p === null || $p === []) {
                return self::invalid('invalid_picture_ids', 'picture_ids: lista com ao menos uma imagem.');
            }
            $fields['picture_ids'] = $p;
        }
        if (array_key_exists('seller_custom_field', $changes)) {
            $s = $changes['seller_custom_field'];
            if (!is_string($s) || mb_strlen(trim($s)) > 100) {
                return self::invalid('invalid_seller_custom_field', 'seller_custom_field inválido.');
            }
            $fields['seller_custom_field'] = trim($s);
        }
        if ($fields === []) {
            return self::invalid('nothing_to_change', 'Informe price, available_quantity, picture_ids ou seller_custom_field.');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $existing = self::variations($item);
        $target = null;
        foreach ($existing as $v) {
            if ($v['id'] === $variationId) {
                $target = $v;
            }
        }
        if ($target === null) {
            return self::invalid('variation_not_found', 'Variação não encontrada neste anúncio.');
        }
        if (($item['status'] ?? '') === 'closed') {
            return self::invalid('item_closed', 'Anúncio finalizado não aceita alterações.');
        }
        if (isset($fields['price']) && (float) $target['price'] > 0 && abs($fields['price'] - (float) $target['price']) / (float) $target['price'] > self::PRICE_JUMP && !$confirm) {
            return self::invalid('confirmation_required', 'Mudança de preço acima de 50% (de ' . $target['price'] . ' para ' . $fields['price'] . '): reenvie com confirm=true.');
        }
        $unchanged = true;
        foreach ($fields as $k => $v) {
            $current = $k === 'picture_ids' ? $target['picture_ids'] : ($target[$k] ?? null);
            $unchanged = $unchanged && $current == $v;
        }
        if ($unchanged) {
            return ['success' => true, 'changed' => false, 'item_id' => $item['id'], 'variation_id' => $variationId, 'message' => 'Nada a alterar: os valores já são esses.'];
        }
        $list = [];
        foreach ($existing as $v) {
            $list[] = $v['id'] === $variationId ? ['id' => (int) $variationId] + $fields : ['id' => (int) $v['id']];
        }

        return $this->write('update_variation', $provider, $item, ['variations' => self::variationSnapshot($item)], ['variation_id' => $variationId, 'fields' => array_map(static fn (mixed $v): mixed => is_array($v) ? count($v) . ' itens' : $v, $fields)],
            fn (): array => $this->send('PUT', '/items/' . $item['id'], [], ['variations' => $list], $provider),
            static fn (array $after): array => ['variations' => self::variationSnapshot($after)],
            static fn (array $a): bool => count($a['variations']) === count($existing));
    }

    /** Removes one variation: never the last one; with stock or sales only with confirm=true. @return array<string, mixed> */
    public function removeVariation(People $provider, string $sellerId, string $itemId, mixed $variationId, bool $confirm = false): array
    {
        $variationId = self::variationId($variationId);
        if ($variationId === null) {
            return self::invalid('invalid_variation_id', 'variation_id inválido.');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        $existing = self::variations($item);
        $target = null;
        foreach ($existing as $v) {
            if ($v['id'] === $variationId) {
                $target = $v;
            }
        }
        if ($target === null) {
            return self::invalid('variation_not_found', 'Variação não encontrada neste anúncio.');
        }
        if (count($existing) <= 1) {
            return self::invalid('last_variation', 'Não é permitido remover a última variação; para encerrar o anúncio use o status.');
        }
        if (($target['available_quantity'] > 0 || $target['sold_quantity'] > 0) && !$confirm) {
            return self::invalid('confirmation_required', 'A variação tem estoque (' . $target['available_quantity'] . ') ou vendas (' . $target['sold_quantity'] . '): reenvie com confirm=true.');
        }

        return $this->write('remove_variation', $provider, $item, ['variations' => self::variationSnapshot($item)], ['variation_id' => $variationId, 'confirm' => $confirm],
            fn (): array => $this->send('DELETE', '/items/' . $item['id'] . '/variations/' . $variationId, [], null, $provider),
            static fn (array $after): array => ['variations' => self::variationSnapshot($after)],
            static fn (array $a): bool => !in_array($variationId, array_column($a['variations'], 'id'), true));
    }

    /**
     * Sets attributes of the listing (only the ones sent change). Clearing an attribute (null value) needs confirm=true.
     *
     * @param mixed $attributes list of {id, value_id|value_name} @return array<string, mixed>
     */
    public function setAttributes(People $provider, string $sellerId, string $itemId, mixed $attributes, bool $confirm = false): array
    {
        if (!is_array($attributes) || !array_is_list($attributes) || $attributes === [] || count($attributes) > self::MAX_ATTRIBUTES) {
            return self::invalid('invalid_attributes', 'Informe de 1 a ' . self::MAX_ATTRIBUTES . ' atributos {id, value_id ou value_name}.');
        }
        $body = [];
        $clears = false;
        foreach ($attributes as $a) {
            if (!is_array($a) || !is_string($a['id'] ?? null) || preg_match('/^[A-Z0-9_]{2,60}$/', $a['id']) !== 1 || isset($body[$a['id']])) {
                return self::invalid('invalid_attributes', 'Cada atributo precisa de id (MAIÚSCULAS, sem repetir) e valor.');
            }
            $row = ['id' => $a['id']];
            $valueId = $a['value_id'] ?? null;
            $valueName = $a['value_name'] ?? null;
            if ($valueId !== null && (!is_string($valueId) || preg_match('/^[0-9-]{1,20}$/', $valueId) !== 1)) {
                return self::invalid('invalid_attributes', 'value_id inválido em ' . $a['id'] . '.');
            }
            if ($valueName !== null && (!is_string($valueName) || mb_strlen(trim($valueName)) > 255)) {
                return self::invalid('invalid_attributes', 'value_name inválido em ' . $a['id'] . '.');
            }
            if ($valueId === null && ($valueName === null || trim($valueName) === '')) {
                if (!array_key_exists('value_name', $a) && !array_key_exists('value_id', $a)) {
                    return self::invalid('invalid_attributes', 'Informe value_id ou value_name em ' . $a['id'] . '.');
                }
                $clears = true;
                $row += ['value_id' => null, 'value_name' => null];
            } else {
                $valueId !== null ? $row['value_id'] = $valueId : null;
                $valueName !== null ? $row['value_name'] = trim($valueName) : null;
            }
            $body[$a['id']] = $row;
        }
        if ($clears && !$confirm) {
            return self::invalid('confirmation_required', 'Limpar atributo pode derrubar a qualidade ou tirar o anúncio do catálogo: reenvie com confirm=true.');
        }
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        if (($item['status'] ?? '') === 'closed') {
            return self::invalid('item_closed', 'Anúncio finalizado não aceita alterações.');
        }
        $ids = array_keys($body);
        $snap = static function (array $i) use ($ids): array {
            $out = [];
            foreach ((array) ($i['attributes'] ?? []) as $a) {
                if (is_array($a) && in_array((string) ($a['id'] ?? ''), $ids, true)) {
                    $out[(string) $a['id']] = ['value_id' => $a['value_id'] ?? null, 'value_name' => self::text($a['value_name'] ?? null)];
                }
            }

            return ['attributes' => $out];
        };

        return $this->write('set_attributes', $provider, $item, $snap($item), ['attributes' => $ids, 'clears' => $clears], fn (): array => $this->send('PUT', '/items/' . $item['id'], [], ['attributes' => array_values($body)], $provider),
            $snap, static fn (array $a): bool => true);
    }

    /** Moves the listing to another listing type allowed by Mercado Livre (upgrade/downgrade); changes the fees, so confirm=true. @return array<string, mixed> */
    public function changeListingType(People $provider, string $sellerId, string $itemId, mixed $listingTypeId, bool $confirm = false): array
    {
        if (!is_string($listingTypeId) || preg_match('/^[a-z_]{3,30}$/', trim($listingTypeId)) !== 1) {
            return self::invalid('invalid_listing_type', 'listing_type_id inválido (ex.: gold_special, gold_pro).');
        }
        $listingTypeId = trim($listingTypeId);
        $found = $this->fetchItem($provider, $sellerId, $itemId);
        if (!isset($found['item'])) {
            return $found;
        }
        $item = $found['item'];
        if (($item['listing_type_id'] ?? null) === $listingTypeId) {
            return ['success' => true, 'changed' => false, 'item_id' => $item['id'], 'message' => 'O anúncio já é deste tipo.', 'listing_type_id' => $listingTypeId];
        }
        $allowed = [];
        foreach (['available_upgrades', 'available_downgrades'] as $path) {
            $r = $this->send('GET', '/items/' . $item['id'] . '/' . $path, [], null, $provider);
            if (!$r['ok']) {
                return $this->failure($r, 'change_listing_type');
            }
            $allowed = array_merge($allowed, array_column(self::typeRows($r['body']), 'id'));
        }
        if (!in_array($listingTypeId, $allowed, true)) {
            return self::invalid('listing_type_not_available', 'O Mercado Livre não permite este tipo para o anúncio agora; permitidos: ' . ($allowed === [] ? 'nenhum' : implode(', ', $allowed)) . '.');
        }
        if (!$confirm) {
            return self::invalid('confirmation_required', 'A troca do tipo (' . ($item['listing_type_id'] ?? '?') . ' → ' . $listingTypeId . ') muda tarifas e exposição: reenvie com confirm=true.');
        }

        return $this->write('change_listing_type', $provider, $item, ['listing_type_id' => $item['listing_type_id'] ?? null], ['listing_type_id' => $listingTypeId], fn (): array => $this->send('POST', '/items/' . $item['id'] . '/listing_type', [], ['id' => $listingTypeId], $provider),
            static fn (array $after): array => ['listing_type_id' => $after['listing_type_id'] ?? null],
            static fn (array $a): bool => $a['listing_type_id'] === $listingTypeId);
    }

    // --------------------------------------------------------------- internals

    /**
     * Common write flow: send, read again, compare, answer before/after and log. $verify tells whether the read-back
     * shows the change (when not, the answer says so instead of claiming success).
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $before
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function write(string $operation, People $provider, array $item, array $before, array $request, callable $send, callable $snapshot, callable $verify): array
    {
        $itemId = (string) $item['id'];
        $result = $send();
        if (!$result['ok']) {
            $this->log($operation, 'failed', $provider, $itemId, $before, $request, null, $result['status']);

            return ['changed' => false, 'item_id' => $itemId] + $this->failure($result, $operation);
        }
        $reread = $this->fetchItemRaw($provider, $itemId);
        if ($reread === null) {
            $this->log($operation, 'sent', $provider, $itemId, $before, $request, null, $result['status'], 'reread_failed');

            return ['success' => true, 'changed' => null, 'item_id' => $itemId, 'http_status' => $result['status'], 'before' => $before, 'after' => null, 'warning' => 'Enviado, mas não foi possível reler o anúncio para confirmar.'];
        }
        $after = $snapshot($reread);
        $applied = (bool) $verify($after);
        $this->log($operation, $applied ? 'changed' : 'not_applied', $provider, $itemId, $before, $request, $after, $result['status']);
        $out = ['success' => true, 'changed' => $applied, 'item_id' => $itemId, 'http_status' => $result['status'], 'before' => $before, 'after' => $after];
        if (!$applied) {
            $out['warning'] = 'O Mercado Livre aceitou o pedido, mas a releitura não mostra a alteração (pode estar em processamento ou ter sido ignorada).';
        }

        return $out;
    }

    /** @return array{item?: array<string, mixed>}|array<string, mixed> */
    private function fetchItem(People $provider, string $sellerId, string $itemId): array
    {
        $itemId = strtoupper(trim($itemId));
        if (preg_match(self::ITEM_ID, $itemId) !== 1) {
            return self::invalid('invalid_item_id', 'item_id inválido (ex.: MLB1234567890).');
        }
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $result = $this->send('GET', '/items/' . $itemId, ['include_attributes' => 'all'], null, $provider);
        if ($result['status'] === 404 || ($result['ok'] && (string) ($result['body']['seller_id'] ?? '') !== trim($sellerId))) {
            return self::invalid('item_not_found', 'Anúncio não encontrado para este vendedor.');
        }
        if (!$result['ok']) {
            return $this->failure($result, 'get_item');
        }

        return ['item' => $result['body'] + ['id' => $itemId]];
    }

    /** @return array<string, mixed>|null */
    private function fetchItemRaw(People $provider, string $itemId): ?array
    {
        $result = $this->send('GET', '/items/' . $itemId, ['include_attributes' => 'all'], null, $provider);

        return $result['ok'] ? $result['body'] : null;
    }

    private function maxPictures(string $categoryId, People $provider): ?int
    {
        if ($categoryId === '') {
            return null;
        }
        $result = $this->send('GET', '/categories/' . rawurlencode($categoryId), [], null, $provider);
        $max = $result['ok'] ? ($result['body']['settings']['max_pictures_per_item'] ?? $result['body']['max_pictures_per_item'] ?? null) : null;

        return is_numeric($max) && (int) $max > 0 ? (int) $max : null;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private static function summary(array $item): array
    {
        return array_filter([
            'id' => $item['id'] ?? null, 'title' => self::text($item['title'] ?? null), 'status' => $item['status'] ?? null, 'sub_status' => (array) ($item['sub_status'] ?? []), 'tags' => array_slice((array) ($item['tags'] ?? []), 0, 30),
            'category_id' => $item['category_id'] ?? null, 'listing_type_id' => $item['listing_type_id'] ?? null, 'condition' => $item['condition'] ?? null, 'price' => $item['price'] ?? null, 'currency_id' => $item['currency_id'] ?? null,
            'available_quantity' => $item['available_quantity'] ?? null, 'sold_quantity' => $item['sold_quantity'] ?? null, 'health' => $item['health'] ?? null, 'permalink' => self::text($item['permalink'] ?? null),
            'catalog_listing' => $item['catalog_listing'] ?? null, 'seller_custom_field' => self::text($item['seller_custom_field'] ?? null),
            'pictures_count' => count((array) ($item['pictures'] ?? [])), 'variations_count' => count((array) ($item['variations'] ?? [])), 'attributes_count' => count((array) ($item['attributes'] ?? [])),
            'date_created' => $item['date_created'] ?? null, 'last_updated' => $item['last_updated'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /** @param array<string, mixed> $item @return list<array<string, mixed>> */
    private static function variations(array $item): array
    {
        $rows = [];
        foreach ((array) ($item['variations'] ?? []) as $v) {
            if (!is_array($v) || !isset($v['id'])) {
                continue;
            }
            $combos = [];
            foreach ((array) ($v['attribute_combinations'] ?? []) as $c) {
                if (is_array($c) && isset($c['id'])) {
                    $combos[] = ['id' => (string) $c['id'], 'name' => self::text($c['name'] ?? null), 'value_id' => isset($c['value_id']) ? (string) $c['value_id'] : null, 'value_name' => self::text($c['value_name'] ?? null)];
                }
            }
            $sku = self::text($v['seller_custom_field'] ?? null);
            foreach ((array) ($v['attributes'] ?? []) as $a) {
                if ($sku === null && is_array($a) && ($a['id'] ?? '') === 'SELLER_SKU') {
                    $sku = self::text($a['value_name'] ?? null);
                }
            }
            $rows[] = ['id' => (string) $v['id'], 'price' => $v['price'] ?? null, 'available_quantity' => (int) ($v['available_quantity'] ?? 0), 'sold_quantity' => (int) ($v['sold_quantity'] ?? 0),
                'seller_custom_field' => $sku, 'attribute_combinations' => $combos, 'picture_ids' => array_values(array_map('strval', (array) ($v['picture_ids'] ?? []))), 'user_product_id' => self::text($v['user_product_id'] ?? null)];
        }

        return $rows;
    }

    /** @param array<string, mixed> $item @return list<array<string, mixed>> */
    private static function pictures(array $item): array
    {
        $rows = [];
        foreach ((array) ($item['pictures'] ?? []) as $p) {
            if (is_array($p) && isset($p['id'])) {
                $rows[] = array_filter(['id' => (string) $p['id'], 'url' => self::text($p['secure_url'] ?? $p['url'] ?? null), 'size' => self::text($p['size'] ?? null), 'max_size' => self::text($p['max_size'] ?? null)], static fn (mixed $v): bool => $v !== null);
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $item @return list<string> */
    private static function pictureIds(array $item): array
    {
        return array_column(self::pictures($item), 'id');
    }

    /** @param array<string, mixed> $item @return list<array<string, mixed>> */
    private static function variationSnapshot(array $item): array
    {
        return array_map(static fn (array $v): array => ['id' => $v['id'], 'price' => $v['price'], 'available_quantity' => $v['available_quantity'], 'sold_quantity' => $v['sold_quantity'], 'seller_custom_field' => $v['seller_custom_field'], 'pictures' => count($v['picture_ids'])], self::variations($item));
    }

    /** @param mixed $raw @return list<array<string, mixed>>|null */
    private static function combinations(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > 6) {
            return null;
        }
        $out = [];
        $seen = [];
        foreach ($raw as $c) {
            if (!is_array($c) || !is_string($c['id'] ?? null) || preg_match('/^[A-Z0-9_]{2,60}$/', $c['id']) !== 1 || isset($seen[$c['id']])) {
                return null;
            }
            $seen[$c['id']] = true;
            $row = ['id' => $c['id']];
            if (isset($c['value_id']) && is_string($c['value_id']) && preg_match('/^[0-9]{1,20}$/', $c['value_id']) === 1) {
                $row['value_id'] = $c['value_id'];
            } elseif (isset($c['value_name']) && is_string($c['value_name']) && trim($c['value_name']) !== '' && mb_strlen(trim($c['value_name'])) <= 255) {
                $row['value_name'] = trim($c['value_name']);
            } else {
                return null;
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Same value on every attribute, by value_id or (case-insensitive) value_name. @param list<array<string, mixed>> $a @param list<array<string, mixed>> $b */
    private static function sameCombination(array $a, array $b): bool
    {
        $index = static function (array $combos): array {
            $out = [];
            foreach ($combos as $c) {
                $out[(string) $c['id']] = $c;
            }

            return $out;
        };
        $a = $index($a);
        $b = $index($b);
        foreach ($a as $id => $x) {
            $y = $b[$id] ?? null;
            if ($y === null) {
                return false;
            }
            $sameId = ($x['value_id'] ?? null) !== null && ($y['value_id'] ?? null) !== null && (string) $x['value_id'] === (string) $y['value_id'];
            $sameName = ($x['value_name'] ?? null) !== null && ($y['value_name'] ?? null) !== null && mb_strtolower((string) $x['value_name']) === mb_strtolower((string) $y['value_name']);
            if (!$sameId && !$sameName) {
                return false;
            }
        }

        return count($a) === count($b);
    }

    /** @param mixed $raw @return list<string>|null */
    private static function idList(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 30) {
            return null;
        }
        $out = [];
        foreach ($raw as $id) {
            if (!is_string($id) || trim($id) === '' || strlen($id) > 1000 || preg_match('/\s/', trim($id)) === 1) {
                return null;
            }
            $out[] = trim($id);
        }

        return array_values(array_unique($out));
    }

    private static function variationId(mixed $value): ?string
    {
        $value = is_int($value) ? (string) $value : $value;

        return is_string($value) && preg_match('/^[1-9][0-9]{0,19}$/', trim($value)) === 1 ? trim($value) : null;
    }

    /** @param array<int|string, mixed> $body @return list<array{id: string, name: ?string}> */
    private static function typeRows(array $body): array
    {
        $rows = [];
        foreach ($body as $t) {
            $id = is_array($t) ? ($t['id'] ?? $t['listing_type_id'] ?? null) : (is_string($t) ? $t : null);
            if (is_string($id) && $id !== '') {
                $rows[] = ['id' => $id, 'name' => is_array($t) ? self::text($t['name'] ?? null) : null];
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private static function normalizePerformance(array $body): array
    {
        $buckets = [];
        $pending = [];
        foreach ((array) ($body['buckets'] ?? []) as $b) {
            if (!is_array($b)) {
                continue;
            }
            $buckets[] = ['key' => self::text($b['key'] ?? null), 'status' => self::text($b['status'] ?? null), 'score' => isset($b['score']) ? round((float) $b['score'], 1) : null, 'title' => self::text($b['title'] ?? null)];
            foreach ((array) ($b['variables'] ?? []) as $var) {
                foreach ((array) (is_array($var) ? ($var['rules'] ?? []) : []) as $rule) {
                    if (is_array($rule) && ($rule['status'] ?? '') !== 'COMPLETED') {
                        $pending[] = array_filter(['bucket' => self::text($b['key'] ?? null), 'variable' => self::text($var['key'] ?? null), 'rule' => self::text($rule['key'] ?? null), 'status' => self::text($rule['status'] ?? null),
                            'mode' => self::text($rule['mode'] ?? null), 'progress' => isset($rule['progress']) ? round((float) $rule['progress'], 2) : null, 'title' => self::text($rule['wordings']['title'] ?? null), 'action' => self::text($rule['wordings']['label'] ?? null)], static fn (mixed $v): bool => $v !== null);
                    }
                }
            }
        }

        return ['entity_type' => self::text($body['entity_type'] ?? null), 'score' => $body['score'] ?? null, 'level' => self::text($body['level'] ?? null), 'level_wording' => self::text($body['level_wording'] ?? null),
            'calculated_at' => self::text($body['calculated_at'] ?? null), 'buckets' => $buckets, 'pending_actions_count' => count($pending), 'pending_actions' => array_slice($pending, 0, 50)];
    }

    private static function validDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private static function text(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        $text = preg_replace('/(Bearer\s+)\S+/i', '$1[redacted]', $text) ?? '';
        $text = preg_replace('/APP_USR-[A-Za-z0-9-]+/', '[redacted]', $text) ?? '';

        return mb_substr($text, 0, self::MAX_TEXT);
    }

    /** @param array<string, mixed>|null $json @return array{ok: bool, status: int, body: array<int|string, mixed>} */
    private function send(string $method, string $path, array $query, ?array $json, People $provider): array
    {
        $response = $this->client->sendCommunication($method, $path, $query, $json, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<int|string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre listings failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    /** @return array<string, mixed> */
    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    /** @param array<string, mixed>|null $before @param array<int|string, mixed> $request @param array<string, mixed>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $resource, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre listings ' . $operation . ' ' . $outcome, [
            'company_id' => $provider->getId(), 'resource' => $resource, 'before' => $before, 'request' => $request, 'after' => $after, 'http_status' => $httpStatus, 'reason' => $reason,
        ]);
    }
}
