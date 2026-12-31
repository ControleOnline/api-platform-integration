<?php

namespace ControleOnline\Controller\Marketplace;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\Picking\MarketplacePickingService;
use ControleOnline\Service\Picking\PickingRecheckRules;
use ControleOnline\Service\Picking\PickingRecheckService;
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
        private readonly PickingRecheckService $recheckService,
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

        try {
            $group = $this->pickingService->learnBarcode($provider, (string) ($payload['key'] ?? ''), (string) ($payload['code'] ?? ''), $this->displayId($request, $payload));
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $group === null
            ? new JsonResponse(['error' => 'group_not_found'], Response::HTTP_NOT_FOUND)
            : new JsonResponse(['group' => $group]);
    }

    /**
     * "Reconferir": sends an order ({order_id}: its whole shipment, packed or not) or one product of the
     * "Separados" list ({key}) back to "A separar". Sending it again changes nothing.
     */
    #[Route('/marketplace/picking/recheck', name: 'marketplace_picking_recheck', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function recheck(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $device = trim((string) ($payload['device'] ?? $request->headers->get('DEVICE', '')));
        if (!$this->recheckService->isAllowed($provider, $device)) {
            return new JsonResponse(['error' => PickingRecheckRules::NOT_ALLOWED], Response::HTTP_FORBIDDEN);
        }

        $orderId = $this->requestPayloadService->normalizeOptionalNumericId($payload['order_id'] ?? null);
        $key = trim((string) ($payload['key'] ?? ''));
        if ($orderId) {
            $order = $this->entityManager->getRepository(Order::class)->find($orderId);
            if (!$order instanceof Order || $order->getProvider()?->getId() !== $provider->getId() || $order->getApp() !== Order::APP_MERCADO_LIVRE) {
                return new JsonResponse(['error' => 'order_not_found'], Response::HTTP_NOT_FOUND);
            }
            $result = $this->recheckService->recheckOrder($provider, $order, $this->getAuthenticatedPeople(), $device);
        } elseif ($key !== '') {
            $result = $this->recheckService->recheckGroup($provider, $key, $this->getAuthenticatedPeople(), $device, $this->displayId($request, $payload));
            if ($result === null) {
                return new JsonResponse(['error' => 'group_not_found'], Response::HTTP_NOT_FOUND);
            }
        } else {
            return new JsonResponse(['error' => 'order_id_or_key_required'], Response::HTTP_BAD_REQUEST);
        }

        if ($result['blocked'] !== null) {
            return new JsonResponse(['error' => $result['blocked'], 'order_ids' => $result['order_ids']], Response::HTTP_CONFLICT);
        }
        unset($result['blocked']);

        return new JsonResponse($result);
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
