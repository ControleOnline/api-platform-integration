<?php

declare(strict_types=1);

namespace ControleOnline\Controller\PriceIntelligence;

use ControleOnline\Entity\People;
use ControleOnline\Library\ComprasParaguai\ComprasParaguaiClient;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\PriceIntelligence\ChannelPricingReport;
use ControleOnline\Service\PriceIntelligence\CompetitorPriceService;
use ControleOnline\Service\PriceIntelligence\PriceIntelligenceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Price intelligence (api-platform-integration#576, #577, #604), all scoped to a company the user can access:
 * settings (GET/PUT), Compras Paraguai categories, opportunities, typed competitor prices, on demand collection and
 * the per channel pricing report (read only).
 */
class PriceIntelligenceController extends AbstractController
{
    private const MAX_LIMIT = 200;
    /** Time budget of a collection asked from the screen. */
    private const COLLECT_SECONDS = 45;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly PriceIntelligenceService $intelligence,
        private readonly CompetitorPriceService $competitorPrices,
        private readonly GuzzleSupplierTransport $transport,
        private readonly ChannelPricingReport $report,
    ) {
    }

    #[Route('/integrations/price-intelligence/settings', name: 'integrations_price_intelligence_settings', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function settings(Request $request): JsonResponse
    {
        $company = $this->company($request->query->get('provider_id'));

        return $company === null ? $this->noCompany() : new JsonResponse($this->intelligence->screenSettings($company));
    }

    #[Route('/integrations/price-intelligence/settings', name: 'integrations_price_intelligence_settings_save', methods: ['PUT'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function save(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent() ?: '[]', true);
        $company = is_array($payload) ? $this->company($payload['provider_id'] ?? null) : null;
        if ($company === null) {
            return $this->noCompany();
        }
        try {
            $this->intelligence->saveSettings($company, $payload);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->intelligence->screenSettings($company));
    }

    #[Route('/integrations/price-intelligence/categories', name: 'integrations_price_intelligence_categories', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function categories(): JsonResponse
    {
        try {
            $categories = (new ComprasParaguaiClient($this->transport))->fetchCategories();
        } catch (SupplierException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['categories' => array_map(static fn (string $slug, string $name): array => ['slug' => $slug, 'name' => $name], array_map('strval', array_keys($categories)), array_values($categories))]);
    }

    #[Route('/integrations/price-intelligence/opportunities', name: 'integrations_price_intelligence_opportunities', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function opportunities(Request $request): JsonResponse
    {
        $company = $this->company($request->query->get('provider_id'));
        if ($company === null) {
            return $this->noCompany();
        }
        $rows = $this->intelligence->opportunities(
            $company,
            $request->query->get('source') ?: null,
            trim((string) $request->query->get('search')) ?: null
        );
        if (filter_var($request->query->get('worth_buying'), FILTER_VALIDATE_BOOLEAN)) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['worth_buying'] === true));
        }
        $limit = min(self::MAX_LIMIT, max(1, (int) $request->query->get('limit', 50)));
        $page = max(1, (int) $request->query->get('page', 1));

        return new JsonResponse(['total' => count($rows), 'page' => $page, 'items' => array_slice($rows, ($page - 1) * $limit, $limit)]);
    }

    #[Route('/integrations/price-intelligence/prices', name: 'integrations_price_intelligence_prices', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function price(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent() ?: '[]', true);
        $company = is_array($payload) ? $this->company($payload['provider_id'] ?? null) : null;
        if ($company === null) {
            return $this->noCompany();
        }
        $channel = (string) ($payload['channel'] ?? '');
        $ref = (string) ($payload['ref'] ?? '');
        $url = trim((string) ($payload['url'] ?? ''));
        if (!isset($this->intelligence->settings($company)['channels'][$channel]) || $ref === '' || strlen($ref) > 100
            || !is_numeric($payload['price'] ?? null) || (float) $payload['price'] <= 0 || ($url !== '' && !preg_match('#^https?://#i', $url))) {
            return new JsonResponse(['error' => 'invalid_price_entry'], Response::HTTP_BAD_REQUEST);
        }
        $this->competitorPrices->record((int) $company->getId(), $channel, $ref, [
            'price' => (float) $payload['price'],
            'title' => mb_substr((string) ($payload['title'] ?? ''), 0, 200) ?: null,
            'seller' => mb_substr((string) ($payload['seller'] ?? ''), 0, 80) ?: null,
            'url' => $url !== '' ? mb_substr($url, 0, 500) : null,
        ]);

        return new JsonResponse(['success' => true]);
    }

    #[Route('/integrations/price-intelligence/collect', name: 'integrations_price_intelligence_collect', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function collect(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent() ?: '[]', true);
        $company = is_array($payload) ? $this->company($payload['provider_id'] ?? null) : null;
        if ($company === null) {
            return $this->noCompany();
        }

        return new JsonResponse($this->intelligence->collectCompetitorPrices($company, false, time() + self::COLLECT_SECONDS));
    }

    /** Before/after per product and channel: floor, target next to the channel competitor, margins, deviation. */
    #[Route('/integrations/price-intelligence/channel-prices', name: 'integrations_price_intelligence_channel_prices', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function channelPrices(Request $request): JsonResponse
    {
        $company = $this->company($request->query->get('provider_id'));
        if ($company === null) {
            return $this->noCompany();
        }
        $product = (int) $request->query->get('product_id', 0);

        return new JsonResponse($this->report->build($company, $product > 0 ? $product : null));
    }

    private function noCompany(): JsonResponse
    {
        return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
    }

    private function company(mixed $providerId): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$userPeople instanceof People || (int) $providerId < 1) {
            return null;
        }
        $company = $this->entityManager->getRepository(People::class)->find((int) $providerId);
        if (!$company instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople) ? $company : null;
    }
}
