<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Product Ads of Mercado Livre for the API and the MCP tools (api-platform-integration#430, epic #415).
 *
 * Official endpoints (developers.mercadolivre.com.br, "Product Ads para Catálogo e User Products" and the Product
 * Ads reference "Modify campaign"; {site} = advertiser site_id, e.g. MLB):
 * - GET /advertising/advertisers?product_id=PADS                                          advertisers (Api-Version: 1);
 * - GET /advertising/{site}/advertisers/{adv}/product_ads/campaigns/search                campaigns (+ metrics, metrics_summary);
 * - GET /advertising/{site}/product_ads/campaigns/{id}                                    one campaign (+ metrics);
 * - GET /advertising/{site}/advertisers/{adv}/product_ads/ad_groups/search?filters[campaigns]=  ads of a campaign (+ metrics);
 * - PUT /marketplace/advertising/{site}/product_ads/campaigns/{id}                        status (active/paused) and daily budget.
 * All but the first carry `api-version: 2`. Metrics are limited to the last 90 days.
 *
 * Reading changes nothing. The write reads the campaign before, refuses invalid or no-op requests without sending,
 * sends only the changed fields, reads after and logs before/request/after (no tokens).
 */
final class MercadoLivreAdsApi
{
    private const READ = '/advertising';
    private const WRITE = '/marketplace/advertising';

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Advertisers linked to the user for Product Ads. @return array<string, mixed> */
    public function listAdvertisers(People $provider): array
    {
        $result = $this->send('GET', self::READ . '/advertisers', ['product_id' => 'PADS'], null, '1', $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_advertisers');
        }
        $advertisers = array_map(MercadoLivreAds::normalizeAdvertiser(...), MercadoLivreAds::rows($result['body']));

        return ['success' => true, 'advertisers' => $advertisers, 'total' => count($advertisers)];
    }

    /**
     * Campaigns of the advertiser with their metrics (spend, ROAS, ACOS, ...) over the window; summary=true adds the total.
     *
     * @return array<string, mixed>
     */
    public function listCampaigns(People $provider, ?string $advertiserId = null, ?string $status = null, mixed $dateFrom = null, mixed $dateTo = null, mixed $metrics = null, int $limit = 50, int $offset = 0, bool $summary = false): array
    {
        $query = ['limit' => max(1, min(50, $limit)), 'offset' => max(0, min(9999, $offset))];
        if ($status !== null && $status !== '') {
            $status = strtolower(trim($status));
            if (!in_array($status, [...MercadoLivreAds::STATUSES, 'deleted'], true)) {
                return self::invalid('invalid_status', 'status deve ser active, paused ou deleted.');
            }
            $query['filters[status]'] = $status;
        }
        $metricQuery = $this->metricQuery($dateFrom, $dateTo, $metrics);
        if (isset($metricQuery['error'])) {
            return $metricQuery;
        }
        $adv = $this->resolveAdvertiser($provider, $advertiserId);
        if (isset($adv['error'])) {
            return $adv;
        }
        $query += $metricQuery['query'];
        if ($summary) {
            $query['metrics_summary'] = 'true';
        }
        $result = $this->send('GET', self::READ . '/' . $adv['site_id'] . '/advertisers/' . $adv['advertiser_id'] . '/product_ads/campaigns/search', $query, null, '2', $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_campaigns');
        }
        $campaigns = array_map(MercadoLivreAds::normalizeCampaign(...), MercadoLivreAds::rows($result['body']));
        $out = [
            'success' => true,
            'advertiser_id' => $adv['advertiser_id'],
            'site_id' => $adv['site_id'],
            'period' => $metricQuery['period'],
            'campaigns' => $campaigns,
            'summary' => self::summary($campaigns),
            'paging' => $result['body']['paging'] ?? null,
        ];
        if ($summary && is_array($result['body']['metrics_summary'] ?? null)) {
            $out['metrics_summary'] = MercadoLivreAds::normalizeMetrics($result['body']['metrics_summary']);
        }

        return $out;
    }

    /** One campaign; with a window it carries the metrics. @return array<string, mixed> */
    public function getCampaign(People $provider, string $campaignId, ?string $advertiserId = null, mixed $dateFrom = null, mixed $dateTo = null, mixed $metrics = null, bool $withMetrics = true): array
    {
        if (!MercadoLivreAds::validId($campaignId)) {
            return self::invalid('invalid_campaign_id', 'campaign_id inválido.');
        }
        $query = [];
        $period = null;
        if ($withMetrics) {
            $metricQuery = $this->metricQuery($dateFrom, $dateTo, $metrics);
            if (isset($metricQuery['error'])) {
                return $metricQuery;
            }
            $query = $metricQuery['query'];
            $period = $metricQuery['period'];
        }
        $adv = $this->resolveAdvertiser($provider, $advertiserId);
        if (isset($adv['error'])) {
            return $adv;
        }
        $campaign = $this->readCampaign($provider, $adv['site_id'], $campaignId, $query);
        if (isset($campaign['error'])) {
            return $campaign;
        }

        return ['success' => true, 'advertiser_id' => $adv['advertiser_id'], 'site_id' => $adv['site_id'], 'period' => $period, 'campaign' => $campaign['campaign']];
    }

    /** Ads (ad groups: item, family or catalog) of a campaign with their metrics. @return array<string, mixed> */
    public function listCampaignAds(People $provider, string $campaignId, ?string $advertiserId = null, mixed $dateFrom = null, mixed $dateTo = null, mixed $metrics = null, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        if (!MercadoLivreAds::validId($campaignId)) {
            return self::invalid('invalid_campaign_id', 'campaign_id inválido.');
        }
        $metricQuery = $this->metricQuery($dateFrom, $dateTo, $metrics);
        if (isset($metricQuery['error'])) {
            return $metricQuery;
        }
        $adv = $this->resolveAdvertiser($provider, $advertiserId);
        if (isset($adv['error'])) {
            return $adv;
        }
        $query = ['limit' => max(1, min(200, $limit)), 'offset' => max(0, min(9999, $offset)), 'filters[campaigns]' => $campaignId] + $metricQuery['query'];
        if ($status !== null && $status !== '') {
            $status = strtolower(trim($status));
            if (preg_match('/^[a-z_]{3,20}$/', $status) !== 1) {
                return self::invalid('invalid_status', 'status inválido.');
            }
            $query['filters[statuses]'] = $status;
        }
        $result = $this->send('GET', self::READ . '/' . $adv['site_id'] . '/advertisers/' . $adv['advertiser_id'] . '/product_ads/ad_groups/search', $query, null, '2', $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_campaign_ads');
        }
        $ads = array_map(MercadoLivreAds::normalizeAd(...), MercadoLivreAds::rows($result['body']));

        return [
            'success' => true,
            'advertiser_id' => $adv['advertiser_id'],
            'site_id' => $adv['site_id'],
            'campaign_id' => $campaignId,
            'period' => $metricQuery['period'],
            'ads' => $ads,
            'paging' => $result['body']['paging'] ?? null,
        ];
    }

    /**
     * Pauses/activates a campaign and/or changes its daily budget. Reads before and after, answers before/after, logs.
     *
     * @param array<string, mixed> $input status (active|paused), budget (daily, > 0)
     * @return array<string, mixed>
     */
    public function updateCampaign(People $provider, string $campaignId, array $input, ?string $advertiserId = null): array
    {
        if (!MercadoLivreAds::validId($campaignId)) {
            return self::invalid('invalid_campaign_id', 'campaign_id inválido.');
        }
        $adv = $this->resolveAdvertiser($provider, $advertiserId);
        if (isset($adv['error'])) {
            return $adv;
        }
        $before = $this->readCampaign($provider, $adv['site_id'], $campaignId, []);
        if (isset($before['error'])) {
            return $before;
        }
        $input = array_intersect_key($input, ['status' => 1, 'budget' => 1]);
        $check = MercadoLivreAds::validateCampaignUpdate($input, $before['campaign']);
        if (!$check['ok']) {
            $unchanged = $check['error'] === 'no_change';
            $this->log('update_campaign', $unchanged ? 'unchanged' : 'refused', $provider, $campaignId, $before['campaign'], $input, null, null, $check['error']);

            return ['success' => $unchanged, 'campaign_id' => $campaignId, 'changed' => false, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before['campaign']];
        }
        $request = $check['request'];
        $result = $this->send('PUT', self::WRITE . '/' . $adv['site_id'] . '/product_ads/campaigns/' . $campaignId, [], $request, '2', $provider);
        if (!$result['ok']) {
            $this->log('update_campaign', 'failed', $provider, $campaignId, $before['campaign'], $request, null, $result['status']);

            return ['campaign_id' => $campaignId, 'changed' => false, 'before' => $before['campaign'], 'request' => $request] + $this->failure($result, 'update_campaign');
        }
        $after = $this->readCampaign($provider, $adv['site_id'], $campaignId, []);
        $afterCampaign = isset($after['error']) ? MercadoLivreAds::normalizeCampaign($result['body']) : $after['campaign'];
        $this->log('update_campaign', 'changed', $provider, $campaignId, $before['campaign'], $request, $afterCampaign);

        return ['success' => true, 'campaign_id' => $campaignId, 'changed' => true, 'request' => $request, 'before' => $before['campaign'], 'after' => $afterCampaign];
    }

    /** @return array{advertiser_id: string, site_id: string}|array<string, mixed> */
    private function resolveAdvertiser(People $provider, ?string $advertiserId): array
    {
        $advertiserId = $advertiserId === null ? null : trim($advertiserId);
        if ($advertiserId !== null && $advertiserId !== '' && !MercadoLivreAds::validId($advertiserId)) {
            return self::invalid('invalid_advertiser_id', 'advertiser_id inválido.');
        }
        $list = $this->listAdvertisers($provider);
        if (empty($list['success'])) {
            return $list;
        }
        $chosen = null;
        foreach ($list['advertisers'] as $advertiser) {
            if ($advertiserId !== null && $advertiserId !== '') {
                if (($advertiser['advertiser_id'] ?? null) === $advertiserId) {
                    $chosen = $advertiser;
                    break;
                }
            } elseif (($advertiser['site_id'] ?? null) === 'MLB') {
                $chosen = $advertiser;
                break;
            }
        }
        $chosen ??= ($advertiserId === null || $advertiserId === '') ? ($list['advertisers'][0] ?? null) : null;
        if ($chosen === null || !isset($chosen['advertiser_id'], $chosen['site_id']) || preg_match('/^[A-Z]{3}$/', $chosen['site_id']) !== 1) {
            return ['success' => false, 'error' => 'advertiser_not_found', 'message' => 'Nenhum anunciante de Product Ads encontrado para esta conta (ative em Mercado Livre > Meu perfil > Publicidade).'];
        }

        return ['advertiser_id' => $chosen['advertiser_id'], 'site_id' => $chosen['site_id']];
    }

    /**
     * @param array<string, scalar> $query
     * @return array{campaign: array<string, mixed>}|array<string, mixed>
     */
    private function readCampaign(People $provider, string $site, string $campaignId, array $query): array
    {
        $result = $this->send('GET', self::READ . '/' . $site . '/product_ads/campaigns/' . $campaignId, $query, null, '2', $provider);
        if (!$result['ok']) {
            return ['campaign_id' => $campaignId] + $this->failure($result, 'get_campaign');
        }
        $body = $result['body'];
        if (array_is_list($body)) { // daily series: the campaign is not in the answer
            return ['campaign' => ['id' => $campaignId, 'daily' => array_map(MercadoLivreAds::normalizeMetrics(...), array_filter($body, 'is_array'))]];
        }

        return ['campaign' => MercadoLivreAds::normalizeCampaign($body)];
    }

    /** @return array{query: array<string, scalar>, period: array<string, string>}|array<string, mixed> */
    private function metricQuery(mixed $from, mixed $to, mixed $metrics): array
    {
        $list = MercadoLivreAds::metrics($metrics);
        if ($list === null) {
            return self::invalid('invalid_metrics', 'metrics contém um valor fora da lista oficial: ' . implode(', ', MercadoLivreAds::ALLOWED_METRICS) . '.');
        }
        $window = MercadoLivreAds::window($from, $to, $this->now());
        if (!$window['ok']) {
            return self::invalid($window['error'], $window['message']);
        }

        return [
            'query' => ['date_from' => $window['date_from'], 'date_to' => $window['date_to'], 'metrics' => implode(',', $list)],
            'period' => ['date_from' => $window['date_from'], 'date_to' => $window['date_to']],
        ];
    }

    /** @param list<array<string, mixed>> $campaigns @return array<string, mixed> */
    private static function summary(array $campaigns): array
    {
        $summary = ['total' => count($campaigns)];
        foreach ($campaigns as $campaign) {
            $key = 'status:' . ($campaign['status'] ?? 'unknown');
            $summary[$key] = ($summary[$key] ?? 0) + 1;
        }

        return $summary;
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function send(string $method, string $path, array $query, ?array $json, string $apiVersion, People $provider): array
    {
        $response = $this->client->sendAdvertising($method, $path, $query, $json, $apiVersion, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre ads failed', ['operation' => $operation, 'http_status' => $result['status']]);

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

    /** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $campaignId, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre ads ' . $operation . ' ' . $outcome, [
            'company_id' => $provider->getId(),
            'campaign_id' => $campaignId,
            'before' => $before,
            'request' => $request,
            'after' => $after,
            'http_status' => $httpStatus,
            'reason' => $reason,
        ]);
    }
}
