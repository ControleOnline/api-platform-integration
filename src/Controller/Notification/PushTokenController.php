<?php

namespace ControleOnline\Controller\Notification;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\People;
use ControleOnline\Service\DevicePushTokenService;
use ControleOnline\Service\DeviceService;
use ControleOnline\Service\TicketPushService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Push token of the current device for the signed-in person
 * (api-platform-integration#375, ui-common#243).
 *
 * Independent of company, admin link or device entity id: the device is found
 * (or created) by its local identifier (body/query "device" or header DEVICE)
 * and the person is always users.people_id, never a value from the request.
 * ROLE_CLIENT is accepted too, so a courier on the Delivery app can register.
 * Responses and logs only carry tokenHash, never the token.
 */
class PushTokenController extends AbstractController
{
    private const ROLES = "is_granted('ROLE_HUMAN') or is_granted('ROLE_CLIENT')";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly DeviceService $deviceService,
        private readonly DevicePushTokenService $pushTokens,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    #[Route('/notifications/push-token', name: 'notification_push_token_put', methods: ['PUT'])]
    #[SecurityAttribute(self::ROLES)]
    public function register(Request $request): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        $payload = $this->payload($request);
        $input = DevicePushTokenService::validate($payload);
        if ($input['error'] !== '') {
            return $this->error($input['error'], $input['message'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $identifier = DevicePushTokenService::normalizeDevice($this->deviceService->resolveDeviceIdentifier($request, $payload));
        if ($identifier === '') {
            return $this->deviceNotIdentified();
        }

        $device = $this->deviceService->discoveryDevice($identifier);
        $peopleId = (int) $people->getId();
        // Shared by every app on the phone (app-community#2129); optional.
        $phoneId = DevicePushTokenService::normalizePhoneId($payload['phoneId'] ?? null);
        $result = $this->pushTokens->register(
            $device->getId(),
            $input['app'],
            $input['platform'],
            $input['token'],
            $peopleId,
            isset($payload['alias']) ? (string) $payload['alias'] : null,
            $phoneId,
        );
        // The row was written with SQL; keep the managed entity in sync.
        $this->entityManager->refresh($device);

        $tokenHash = TicketPushService::tokenHash($input['token']);
        $this->logger?->info('Device push token registered.', [
            'deviceEntityId' => $device->getId(),
            'app' => $input['app'],
            'platform' => $input['platform'],
            'peopleId' => $peopleId,
            'tokenHash' => $tokenHash,
            'phoneId' => $phoneId,
            'removedElsewhere' => $result['removedElsewhere'],
        ]);

        return new JsonResponse([
            'registered' => true,
            'deviceEntityId' => $device->getId(),
            'app' => $input['app'],
            'platform' => $input['platform'],
            'tokenHash' => $tokenHash,
            'phoneId' => $phoneId,
            'updatedAt' => $result['updatedAt'],
        ]);
    }

    #[Route('/notifications/push-token', name: 'notification_push_token_delete', methods: ['DELETE'])]
    #[SecurityAttribute(self::ROLES)]
    public function remove(Request $request): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        $payload = $this->payload($request) + $request->query->all();
        $input = DevicePushTokenService::validate($payload, false);
        if ($input['error'] !== '') {
            return $this->error($input['error'], $input['message'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $identifier = DevicePushTokenService::normalizeDevice($this->deviceService->resolveDeviceIdentifier($request, $payload));
        if ($identifier === '') {
            return $this->deviceNotIdentified();
        }

        $device = $this->findDevice($identifier);
        $removed = $device instanceof Device
            && $this->pushTokens->remove($device->getId(), $input['app'], $input['platform'], (int) $people->getId());
        if ($removed) {
            $this->entityManager->refresh($device);
            $this->logger?->info('Device push token removed.', [
                'deviceEntityId' => $device->getId(),
                'app' => $input['app'],
                'platform' => $input['platform'],
                'peopleId' => (int) $people->getId(),
            ]);
        }

        return new JsonResponse(['removed' => $removed]);
    }

    #[Route('/notifications/push-status', name: 'notification_push_status', methods: ['GET'])]
    #[SecurityAttribute(self::ROLES)]
    public function status(Request $request): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        $identifier = DevicePushTokenService::normalizeDevice(
            $this->deviceService->resolveDeviceIdentifier($request, $request->query->all())
        );
        if ($identifier === '') {
            return $this->deviceNotIdentified();
        }

        $device = $this->findDevice($identifier);
        $entries = $device instanceof Device ? $this->pushTokens->status($device->getId(), (int) $people->getId()) : [];

        return new JsonResponse([
            'deviceEntityId' => $device instanceof Device ? $device->getId() : null,
            'entries' => $entries,
            'registeredForMe' => in_array(true, array_column($entries, 'mine'), true),
        ]);
    }

    /** Lookup only: GET/DELETE never create a device row. */
    private function findDevice(string $identifier): ?Device
    {
        $device = $this->entityManager->getRepository(Device::class)->findOneBy(['device' => $identifier]);

        return $device instanceof Device ? $device : null;
    }

    private function authenticatedPeople(): ?People
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }

    private function payload(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function deviceNotIdentified(): JsonResponse
    {
        return $this->error(
            'device_not_identified',
            'Aparelho atual não identificado: envie "device" ou o header DEVICE.',
            Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }
}
