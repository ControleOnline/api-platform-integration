<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreListingsApi;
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
 * Listing content, quality and compliance of Mercado Livre (api-platform-integration#435), live on Mercado Livre, no table:
 * - GET    .../listings?item_ids=A,B&include=quality,visits                    up to 20 listings in one call;
 * - GET    .../listings/infractions?item_id=&since=&until=&limit=&offset=      infractions history of the seller;
 * - GET    .../listings/{itemId}[/variations|pictures|attributes|quality|moderation|listing-type|visits?last=&ending=];
 * - POST   .../listings/{itemId}/pictures {source|picture_id}                  adds a picture; replies before/after;
 * - PUT    .../listings/{itemId}/pictures/order {picture_ids}                  reorders (cover first); replies before/after;
 * - DELETE .../listings/{itemId}/pictures/{pictureId}                          removes (never the last, never one a variation uses);
 * - POST   .../listings/{itemId}/variations {attribute_combinations, price, available_quantity, picture_ids, seller_custom_field?};
 * - PUT    .../listings/{itemId}/variations/{variationId} {price?, available_quantity?, picture_ids?, seller_custom_field?, confirm?};
 * - DELETE .../listings/{itemId}/variations/{variationId}[?confirm=true]       never the last; with stock/sales needs confirm;
 * - PUT    .../listings/{itemId}/attributes {attributes: [{id, value_id|value_name}], confirm?};
 * - POST   .../listings/{itemId}/listing-type {listing_type_id, confirm: true}.
 * Every write replies before/after and logs them (no tokens).
 */
class ListingsController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_item_id', 'invalid_item_ids', 'invalid_include', 'invalid_date', 'invalid_picture', 'invalid_picture_ids', 'picture_ids_mismatch', 'invalid_attribute_combinations', 'invalid_price',
        'invalid_available_quantity', 'invalid_seller_custom_field', 'invalid_variation_id', 'nothing_to_change', 'invalid_attributes', 'invalid_listing_type', 'confirmation_required', 'seller_not_configured',
        'attribute_mismatch', 'listing_type_not_available',
    ];
    private const CONFLICT = ['item_closed', 'item_without_variations', 'duplicate_variation', 'last_picture', 'last_variation', 'picture_in_use_by_variation', 'picture_already_present', 'max_pictures_reached'];
    private const NOT_FOUND = ['item_not_found', 'picture_not_found', 'variation_not_found'];
    private const BASE = '/marketplace/integrations/mercadolivre/listings';
    private const ID = ['itemId' => '[A-Za-z]{3}\d{6,20}'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreListingsApi $listings,
    ) {}

    #[Route(self::BASE . '', name: 'marketplace_integrations_mercadolivre_listings_batch_get', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function batch(Request $request): JsonResponse
    {
        $ids = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('item_ids', '')))));
        $include = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('include', '')))));

        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getBatch($c, $seller, $ids, $include));
    }

    #[Route(self::BASE . '/infractions', name: 'marketplace_integrations_mercadolivre_listings_infractions_get', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function infractions(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getInfractions($c, $seller, $q->has('item_id') ? (string) $q->get('item_id') : null, $q->has('since') ? (string) $q->get('since') : null, $q->has('until') ? (string) $q->get('until') : null, (int) $q->get('limit', 20), (int) $q->get('offset', 0)));
    }

    #[Route(self::BASE . '/{itemId}', name: 'marketplace_integrations_mercadolivre_listings_listing_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function listing(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getListing($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/variations', name: 'marketplace_integrations_mercadolivre_listings_variations_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function variations(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getVariations($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/pictures', name: 'marketplace_integrations_mercadolivre_listings_pictures_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function pictures(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getPictures($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/attributes', name: 'marketplace_integrations_mercadolivre_listings_attributes_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function attributes(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getAttributes($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/quality', name: 'marketplace_integrations_mercadolivre_listings_quality_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function quality(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getQuality($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/moderation', name: 'marketplace_integrations_mercadolivre_listings_moderation_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function moderation(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getModeration($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/listing-type', name: 'marketplace_integrations_mercadolivre_listings_listing_type_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function listing_type(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getListingTypes($c, $seller, $itemId));
    }

    #[Route(self::BASE . '/{itemId}/visits', name: 'marketplace_integrations_mercadolivre_listings_visits_get', methods: ['GET'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function visits(string $itemId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->getVisits($c, $seller, $itemId, (int) $request->query->get('last', 30), $request->query->has('ending') ? (string) $request->query->get('ending') : null));
    }

    #[Route(self::BASE . '/{itemId}/pictures', name: 'marketplace_integrations_mercadolivre_listings_picture_add_post', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function addPicture(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->addPicture($c, $seller, $itemId, $payload['source'] ?? null, $payload['picture_id'] ?? null));
    }

    #[Route(self::BASE . '/{itemId}/pictures/order', name: 'marketplace_integrations_mercadolivre_listings_picture_order_put', methods: ['PUT'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function reorderPictures(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->reorderPictures($c, $seller, $itemId, $payload['picture_ids'] ?? null));
    }

    #[Route(self::BASE . '/{itemId}/pictures/{pictureId}', name: 'marketplace_integrations_mercadolivre_listings_picture_remove_delete', methods: ['DELETE'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function removePicture(string $itemId, string $pictureId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->removePicture($c, $seller, $itemId, $pictureId));
    }

    #[Route(self::BASE . '/{itemId}/variations', name: 'marketplace_integrations_mercadolivre_listings_variation_add_post', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function addVariation(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->addVariation($c, $seller, $itemId, $payload));
    }

    #[Route(self::BASE . '/{itemId}/variations/{variationId}', name: 'marketplace_integrations_mercadolivre_listings_variation_update_put', methods: ['PUT'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function updateVariation(string $itemId, string $variationId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->updateVariation($c, $seller, $itemId, $variationId, $payload, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{itemId}/variations/{variationId}', name: 'marketplace_integrations_mercadolivre_listings_variation_remove_delete', methods: ['DELETE'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function removeVariation(string $itemId, string $variationId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c, string $seller): array => $this->listings->removeVariation($c, $seller, $itemId, $variationId, $request->query->get('confirm') === 'true'));
    }

    #[Route(self::BASE . '/{itemId}/attributes', name: 'marketplace_integrations_mercadolivre_listings_attributes_set_put', methods: ['PUT'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function setAttributes(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->setAttributes($c, $seller, $itemId, $payload['attributes'] ?? null, ($payload['confirm'] ?? false) === true));
    }

    #[Route(self::BASE . '/{itemId}/listing-type', name: 'marketplace_integrations_mercadolivre_listings_type_change_post', methods: ['POST'], requirements: self::ID)]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function changeListingType(string $itemId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->listings->changeListingType($c, $seller, $itemId, $payload['listing_type_id'] ?? null, ($payload['confirm'] ?? false) === true));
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
        $result = $action($company, (string) ($state['user_id'] ?? ''));

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';

        return match (true) {
            in_array($error, self::BAD_REQUEST, true) => Response::HTTP_BAD_REQUEST,
            in_array($error, self::NOT_FOUND, true) => Response::HTTP_NOT_FOUND,
            in_array($error, self::CONFLICT, true) => Response::HTTP_CONFLICT,
            default => Response::HTTP_BAD_GATEWAY,
        };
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
