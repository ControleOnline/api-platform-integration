<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreAdsApi;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Product Ads of Mercado Livre (api-platform-integration#430):
 * - GET .../ads/advertisers                         advertisers of the account;
 * - GET .../ads/campaigns                           campaigns + metrics (spend, ROAS, ...); ?status=&date_from=&date_to=&metrics=&summary=1;
 * - GET .../ads/campaigns/{campaignId}              one campaign + metrics;
 * - GET .../ads/campaigns/{campaignId}/ads          ads (ad groups) of the campaign + metrics;
 * - PUT .../ads/campaigns/{campaignId}              {status: active|paused, budget}; answers before/after.
 * All accept provider_id (company) and optionally advertiser_id.
 */
class AdsController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_campaign_id', 'invalid_advertiser_id', 'invalid_status', 'invalid_budget', 'invalid_metrics', 'invalid_dates',
        'period_too_old', 'nothing_to_update', 'budget_jump_too_large',
    ];
    private const CONFLICT = ['campaign_deleted', 'advertiser_not_found'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreAdsApi $ads,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/ads/advertisers', name: 'marketplace_integrations_mercadolivre_ads_advertisers', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function advertisers(Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->ads->listAdvertisers($c));
    }

    #[Route('/marketplace/integrations/mercadolivre/ads/campaigns', name: 'marketplace_integrations_mercadolivre_ads_campaigns', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function campaigns(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->ads->listCampaigns(
            $c,
            $this->optional($q->get('advertiser_id')),
            $this->optional($q->get('status')),
            $this->optional($q->get('date_from')),
            $this->optional($q->get('date_to')),
            $this->optional($q->get('metrics')),
            (int) $q->get('limit', 50),
            (int) $q->get('offset', 0),
            filter_var($q->get('summary', false), FILTER_VALIDATE_BOOLEAN),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/ads/campaigns/{campaignId}', name: 'marketplace_integrations_mercadolivre_ads_campaign', methods: ['GET'], requirements: ['campaignId' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function campaign(string $campaignId, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->ads->getCampaign(
            $c,
            $campaignId,
            $this->optional($q->get('advertiser_id')),
            $this->optional($q->get('date_from')),
            $this->optional($q->get('date_to')),
            $this->optional($q->get('metrics')),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/ads/campaigns/{campaignId}/ads', name: 'marketplace_integrations_mercadolivre_ads_campaign_ads', methods: ['GET'], requirements: ['campaignId' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function campaignAds(string $campaignId, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c): array => $this->ads->listCampaignAds(
            $c,
            $campaignId,
            $this->optional($q->get('advertiser_id')),
            $this->optional($q->get('date_from')),
            $this->optional($q->get('date_to')),
            $this->optional($q->get('metrics')),
            $this->optional($q->get('status')),
            (int) $q->get('limit', 50),
            (int) $q->get('offset', 0),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/ads/campaigns/{campaignId}', name: 'marketplace_integrations_mercadolivre_ads_campaign_update', methods: ['PUT'], requirements: ['campaignId' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function update(string $campaignId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->ads->updateCampaign(
            $c,
            $campaignId,
            $payload,
            $this->optional($payload['advertiser_id'] ?? $request->query->get('advertiser_id')),
        ));
    }

    private function optional(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /** @param array<string, mixed> $payload */
    private function run(Request $request, array $payload, callable $action): JsonResponse
    {
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);
        if (empty($state['connected'])) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $result = $action($company);

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';

        return in_array($error, self::BAD_REQUEST, true)
            ? Response::HTTP_BAD_REQUEST
            : (in_array($error, self::CONFLICT, true) ? Response::HTTP_CONFLICT : Response::HTTP_BAD_GATEWAY);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function resolveCompany(Request $request, array $payload): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$companyId) {
            return null;
        }

        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }
}
