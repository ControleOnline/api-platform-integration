<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Google;

use ControleOnline\Controller\Catalog\RunsCatalogEndpoint;
use ControleOnline\Entity\People;
use ControleOnline\Service\ApiCatalog\GoogleMarketingApiCatalog;
use ControleOnline\Service\Google\AdSenseRequestException;
use ControleOnline\Service\Google\AdSenseService;
use ControleOnline\Service\Google\GoogleAdsReaderService;
use ControleOnline\Service\Google\GoogleAdsRequestException;
use ControleOnline\Service\Google\GoogleAdsWriterService;
use ControleOnline\Service\Google\GoogleAnalyticsRequestException;
use ControleOnline\Service\Google\GoogleAnalyticsService;
use ControleOnline\Service\Google\GoogleMarketingNotConnectedException;
use ControleOnline\Service\Google\GoogleMarketingOAuthService;
use ControleOnline\Service\Google\GoogleMarketingRefreshFailedException;
use ControleOnline\Service\Google\GoogleMarketingScopes;
use ControleOnline\Service\Google\GoogleSearchConsoleRequestException;
use ControleOnline\Service\Google\GoogleSearchConsoleService;
use ControleOnline\Service\PeopleRoleService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Google Analytics, Ads, AdSense and Search Console of a company the user is directly linked to (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
#[Route(GoogleMarketingApiCatalog::BASE)]
final class MarketingController
{
    use RunsCatalogEndpoint;

    public function __construct(
        private readonly PeopleRoleService $roles,
        private readonly GoogleMarketingApiCatalog $catalog,
        private readonly GoogleMarketingOAuthService $connections,
        private readonly GoogleAnalyticsService $analytics,
        private readonly GoogleAdsReaderService $ads,
        private readonly GoogleAdsWriterService $adsWriter,
        private readonly AdSenseService $adsense,
        private readonly GoogleSearchConsoleService $search,
    ) {
    }

    #[Route('/connections', name: 'marketing_google_connections', methods: ['GET'])]
    public function connections(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/connections', fn (People $company): array => array_map(
            fn (string $service): array => $this->connections->getConnectionStatus($company, $service),
            [GoogleMarketingScopes::SET_ANALYTICS, GoogleMarketingScopes::SET_ADS, GoogleMarketingScopes::SET_ADSENSE, GoogleMarketingScopes::SET_WEBMASTERS]
        ));
    }

    #[Route('/analytics-report', name: 'marketing_google_analytics_report', methods: ['GET'])]
    public function analyticsReport(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/analytics-report', fn (People $company, array $in): array => $this->analytics->runReport($company, self::filters($in)));
    }

    #[Route('/ads-campaigns', name: 'marketing_google_ads_campaigns', methods: ['GET'])]
    public function campaigns(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/ads-campaigns', fn (People $company): array => ['campaigns' => $this->ads->listCampaigns($company)]);
    }

    #[Route('/ads-report', name: 'marketing_google_ads_report', methods: ['GET'])]
    public function adsReport(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/ads-report', fn (People $company, array $in): array => ['rows' => $this->ads->runReport($company, self::filters($in))]);
    }

    #[Route('/adsense-report', name: 'marketing_google_adsense_report', methods: ['GET'])]
    public function adsenseReport(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/adsense-report', fn (People $company, array $in): array => $this->adsense->runReport($company, self::filters($in)));
    }

    #[Route('/search-report', name: 'marketing_google_search_report', methods: ['GET'])]
    public function searchReport(Request $request): JsonResponse
    {
        return $this->google($request, 'GET', '/search-report', fn (People $company, array $in): array => $this->search->runReport($company, self::filters($in)));
    }

    #[Route('/ads-campaigns/{campaign_id}/pause', name: 'marketing_google_ads_pause', methods: ['POST'])]
    public function pause(Request $request): JsonResponse
    {
        return $this->google($request, 'POST', '/ads-campaigns/{campaign_id}/pause', fn (People $company, array $in): array => $this->adsWriter->pauseCampaign($company, $in['campaign_id']));
    }

    #[Route('/ads-campaigns/{campaign_id}/resume', name: 'marketing_google_ads_resume', methods: ['POST'])]
    public function resume(Request $request): JsonResponse
    {
        return $this->google($request, 'POST', '/ads-campaigns/{campaign_id}/resume', fn (People $company, array $in): array => $this->adsWriter->resumeCampaign($company, $in['campaign_id']));
    }

    /** @param \Closure(People, array<string, mixed>): array<mixed> $action */
    private function google(Request $request, string $method, string $path, \Closure $action): JsonResponse
    {
        try {
            return $this->run($request, $this->catalog, $method . ' ' . GoogleMarketingApiCatalog::BASE . $path, fn (array $in): array => $action($this->company($in['company_id']), $in));
        } catch (GoogleMarketingNotConnectedException $exception) {
            return new JsonResponse(['error' => 'not_connected', 'message' => "Connect Google {$exception->scopeSet} for this company first."], JsonResponse::HTTP_CONFLICT);
        } catch (GoogleMarketingRefreshFailedException|GoogleAnalyticsRequestException|GoogleAdsRequestException|AdSenseRequestException|GoogleSearchConsoleRequestException $exception) {
            return new JsonResponse(['error' => 'google_failed', 'message' => $exception->getMessage()], JsonResponse::HTTP_BAD_GATEWAY);
        }
    }

    private function company(int $id): People
    {
        foreach ($this->roles->getAccessibleCompaniesForPeople() as $company) {
            if ($company instanceof People && (int) $company->getId() === $id) {
                return $company;
            }
        }

        throw new \InvalidArgumentException('Company is not accessible to the current user');
    }

    /** @param array<string, mixed> $in */
    private static function filters(array $in): array
    {
        $names = ['start_date' => 'startDate', 'end_date' => 'endDate'];
        unset($in['company_id']);

        return array_combine(array_map(static fn (string $name): string => $names[$name] ?? $name, array_keys($in)), array_values($in));
    }
}
