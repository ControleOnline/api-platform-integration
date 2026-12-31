<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Google marketing endpoints (Controller\Google\MarketingController). The panel keeps /marketing/{ga4,ads,...}. */
final class GoogleMarketingApiCatalog extends CompanyApiCatalog
{
    protected const RESOURCE = 'GoogleMarketing';
    protected const KEYWORDS = 'marketing google anúncios campanha ads analytics site visitas adsense busca seo';

    public const BASE = '/marketing/google';

    private const PERIOD = [
        'start_date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'YYYY-MM-DD (default: 30 days ago).'],
        'end_date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'YYYY-MM-DD (default: today).'],
    ];
    private const NAMES = ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_:]{0,99}$'], 'maxItems' => 20];
    private const CAMPAIGN = ['campaign_id' => ['type' => 'string', 'pattern' => '^\d{1,20}$']];

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/connections' => self::read('Which Google services (analytics, ads, adsense, webmasters) are connected for the company.'),
            'GET ' . self::BASE . '/analytics-report' => self::read('GA4 sessions, users and conversions of the period. Use metrics and dimensions to refine.', self::PERIOD + [
                'metrics' => self::NAMES,
                'dimensions' => self::NAMES,
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
            ]),
            'GET ' . self::BASE . '/ads-campaigns' => self::read('Google Ads campaigns of the company with status, channel and budget.'),
            'GET ' . self::BASE . '/ads-report' => self::read('Google Ads report of the period: impressions, clicks, CTR, cost and conversions.', self::PERIOD + [
                'segment' => ['type' => 'string', 'enum' => ['campaign', 'date', 'device']],
            ]),
            'GET ' . self::BASE . '/adsense-report' => self::read('AdSense revenue, RPM, impressions and clicks of the period.', self::PERIOD + [
                'metrics' => self::NAMES,
                'dimensions' => self::NAMES,
            ]),
            'GET ' . self::BASE . '/search-report' => self::read('Organic search (Search Console): clicks, impressions, CTR and average position by query, page, device or country.', self::PERIOD + [
                'dimensions' => self::NAMES,
            ]),
            'POST ' . self::BASE . '/ads-campaigns/{campaign_id}/pause' => self::write('Pauses a Google Ads campaign.', params: self::CAMPAIGN),
            'POST ' . self::BASE . '/ads-campaigns/{campaign_id}/resume' => self::write('Resumes a paused Google Ads campaign.', params: self::CAMPAIGN),
        ];
    }
}
