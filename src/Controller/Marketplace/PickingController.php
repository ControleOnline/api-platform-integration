<?php

namespace ControleOnline\Controller\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\Picking\MarketplacePickingService;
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
 * Picking (separação) display endpoints, api-platform-integration#274: the list of products to pick from
 * the pending marketplace shipments, resolving a scanned code, recording a picked quantity and teaching a
 * barcode to a product.
 */
class PickingController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MarketplacePickingService $pickingService,
    ) {}

    #[Route('/marketplace/picking', name: 'marketplace_picking_board', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function board(Request $request): JsonResponse
    {
        $provider = $this->resolveProvider($request, []);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->pickingService->board($provider, $this->displayId($request, [])));
    }

    #[Route('/marketplace/picking/scan', name: 'marketplace_picking_scan', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function scan(Request $request): JsonResponse
    {
        $provider = $this->resolveProvider($request, []);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        // Always 200: "not in the list" is an answer the display shows, not an error.
        return new JsonResponse($this->pickingService->scan($provider, (string) $request->query->get('code', ''), $this->displayId($request, [])));
    }

    #[Route('/marketplace/picking/pick', name: 'marketplace_picking_pick', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function pick(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->pickingService->pick(
                $provider,
                (string) ($payload['key'] ?? ''),
                (float) ($payload['quantity'] ?? 0),
                (string) ($payload['idempotency_key'] ?? ''),
                $this->getAuthenticatedPeople(),
                isset($payload['device']) ? (string) $payload['device'] : null,
                $this->displayId($request, $payload),
            );
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        if ($result['group'] === null) {
            return new JsonResponse(['error' => 'group_not_found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($result);
    }

    #[Route('/marketplace/picking/barcode', name: 'marketplace_picking_barcode', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function barcode(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $group = $this->pickingService->learnBarcode($provider, (string) ($payload['key'] ?? ''), (string) ($payload['code'] ?? ''), $this->displayId($request, $payload));

        return $group === null
            ? new JsonResponse(['error' => 'group_not_found'], Response::HTTP_NOT_FOUND)
            : new JsonResponse(['group' => $group]);
    }

    /** Display whose matrix filters the list (api-platform-queue#24); null = company rule. */
    private function displayId(Request $request, array $payload): ?int
    {
        return $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['display_id'] ?? $request->query->get('display_id')
        );
    }

    private function parseJsonBody(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
    }

    private function resolveProvider(Request $request, array $payload): ?People
    {
        $providerId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$providerId) {
            return null;
        }

        $provider = $this->entityManager->getRepository(People::class)->find($providerId);
        $userPeople = $this->getAuthenticatedPeople();
        if (!$provider instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $provider->getId() || $this->peopleService->canAccessCompany($provider, $userPeople)
            ? $provider
            : null;
    }

    private function getAuthenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }
}
