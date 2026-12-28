<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreShippingService;
use ControleOnline\Message\PrintMercadoLivreLabelsMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use ControleOnline\Service\PrintService;
use ControleOnline\Service\MercadoLivre\LabelSpoolGuard;
use ControleOnline\Entity\Spool;
use Symfony\Component\Lock\LockFactory;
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
 * Conference display endpoints for Mercado Livre shipments: the day's pending labels, printing them in one
 * go, resolving a scanned label to its order and marking a shipment as packed.
 */
class ShippingLabelController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreShippingService $shippingService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MessageBusInterface $bus,
        private readonly PrintService $printService,
        private readonly LabelSpoolGuard $labelSpoolGuard,
        private readonly LockFactory $lockFactory,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/shipments/pending', name: 'marketplace_integrations_mercadolivre_shipments_pending', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function pending(Request $request): JsonResponse
    {
        $provider = $this->resolveProvider($request, []);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $refresh = !in_array((string) $request->query->get('refresh', '1'), ['0', 'false'], true);

        return new JsonResponse($this->shippingService->summarize(
            $this->shippingService->collectShipments($provider, $refresh)
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/shipments/labels', name: 'marketplace_integrations_mercadolivre_shipments_labels', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function labels(Request $request): JsonResponse
    {
        $payload = $this->parseJsonBody($request);
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $orderIds = is_array($payload['order_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $payload['order_ids'])))
            : null;
        $onlyUnprinted = !in_array($payload['only_unprinted'] ?? true, [false, 'false', 0, '0'], true);
        $format = ($payload['format'] ?? 'pdf') === 'zpl2' ? 'zpl2' : 'pdf';

        // target=device (api-platform-integration#476, #594): the app cannot render PDFs, so the labels are
        // rasterized on the server and queued in the spool of the thermal printer, one job (and one cut) per
        // label. The request only carries ids and is answered at once; the worker builds the labels and each
        // spool wakes the printing device by Firebase when it is ready.
        if (($payload['target'] ?? null) === 'device') {
            $device = trim((string) ($payload['device'] ?? ''));
            if ($device === '') {
                return new JsonResponse(['error' => 'device_required'], Response::HTTP_BAD_REQUEST);
            }
            // The same label never enters the queue twice (#607): checked and created under one lock, so two
            // taps (or a request sent twice) arriving together still give one spool.
            $key = LabelSpoolGuard::key($orderIds);
            $lock = $this->lockFactory->createLock('ml-label-spool:' . $device, 30);
            $lock->acquire(true);
            try {
                $active = $this->labelSpoolGuard->findActive($device, $key);
                if ($active instanceof Spool) {
                    return new JsonResponse(['target' => 'device', 'queued' => true, 'duplicate' => true, 'spool' => (int) $active->getId(), 'pages' => 1, 'printed' => [], 'failed' => []], Response::HTTP_ACCEPTED);
                }
                try {
                    // Pending spool + "print.request" by Firebase at once: the device knows work is on the way.
                    $pending = $this->printService->createPendingRawSpool($device, $provider);
                } catch (\InvalidArgumentException $error) {
                    return new JsonResponse(['error' => 'printer_not_found'], Response::HTTP_BAD_REQUEST);
                }
                $this->labelSpoolGuard->mark($pending, $key);
            } finally {
                $lock->release();
            }
            $printedBy = $this->getAuthenticatedPeople();
            $this->bus->dispatch(new PrintMercadoLivreLabelsMessage(
                (int) $provider->getId(),
                $orderIds,
                $onlyUnprinted,
                $device,
                $printedBy instanceof People ? (int) $printedBy->getId() : null,
                (int) $pending->getId(),
            ));

            // pages = 1 batch queued: apps that read pages > 0 show "sent to the printer".
            return new JsonResponse(['target' => 'device', 'queued' => true, 'spool' => (int) $pending->getId(), 'pages' => 1, 'printed' => [], 'failed' => []], Response::HTTP_ACCEPTED);
        }

        return new JsonResponse($this->shippingService->printLabels(
            $provider,
            $orderIds,
            $onlyUnprinted,
            $format,
            $this->getAuthenticatedPeople()
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/shipments/scan', name: 'marketplace_integrations_mercadolivre_shipments_scan', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function scan(Request $request): JsonResponse
    {
        $provider = $this->resolveProvider($request, []);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->shippingService->resolveScan($provider, (string) $request->query->get('code', ''));

        return new JsonResponse($result, $result['found'] ? Response::HTTP_OK : Response::HTTP_NOT_FOUND);
    }

    #[Route('/marketplace/integrations/mercadolivre/shipments/{orderId}/packed', name: 'marketplace_integrations_mercadolivre_shipments_packed', methods: ['POST'], requirements: ['orderId' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function packed(Request $request, int $orderId): JsonResponse
    {
        $provider = $this->resolveProvider($request, $this->parseJsonBody($request));
        $order = $this->entityManager->getRepository(Order::class)->find($orderId);
        if (!$provider instanceof People || !$order instanceof Order || $order->getProvider()?->getId() !== $provider->getId()) {
            return new JsonResponse(['error' => 'order_not_found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['order_id' => $orderId, 'shipment' => $this->shippingService->markPacked($order)]);
    }

    /** Label options of the company's Mercado Livre settings (read by the labels panel, edited on the settings page). */
    #[Route('/marketplace/integrations/mercadolivre/labels/settings', name: 'marketplace_integrations_mercadolivre_labels_settings', methods: ['GET', 'PUT'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function labelSettings(Request $request): JsonResponse
    {
        $payload = $request->isMethod('PUT') ? $this->parseJsonBody($request) : [];
        $provider = $this->resolveProvider($request, $payload);
        if (!$provider instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        if ($request->isMethod('PUT') && array_key_exists('print_danfe', $payload)) {
            $this->mercadoLivreService->setLabelDanfeEnabled(
                $provider,
                in_array($payload['print_danfe'], [true, 1, '1', 'true', 'on'], true)
            );
        }

        return new JsonResponse(['print_danfe' => $this->mercadoLivreService->isLabelDanfeEnabled($provider)]);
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
