<?php

namespace ControleOnline\Controller\Realtime;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RealtimeFirebase\FirebaseMessagingAccount;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebaseKeys;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebasePublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Where a device reads its realtime inbox and the Firebase custom token for it (api-community#1023).
 * The device comes from query "device" or header DEVICE and must be configured in a company the
 * signed-in person can access.
 */
class FirebaseRealtimeController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly PeopleService $peopleService,
        private readonly FirebaseMessagingAccount $account,
        private readonly RealtimeFirebasePublisher $publisher,
    ) {}

    #[Route('/realtime/firebase', name: 'realtime_firebase_get', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$people instanceof People) {
            return new JsonResponse(['error' => 'people_not_found'], Response::HTTP_UNAUTHORIZED);
        }

        $identifier = trim((string) ($request->query->get('device') ?: $request->headers->get('device', '')));
        if ($identifier === '') {
            return new JsonResponse(['error' => 'device_not_identified'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $device = $this->entityManager->getRepository(Device::class)->findOneBy(['device' => $identifier]);
        // Unknown and foreign devices answer the same, so identifiers cannot be probed.
        if (!$device instanceof Device || !$this->belongsToCaller($device, $people)) {
            return new JsonResponse(['error' => 'device_not_found'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->account->isConfigured() || $this->publisher->enabledDeviceIds([(int) $device->getId()]) === []) {
            return $this->answer(['enabled' => false, 'databaseUrl' => null, 'path' => null, 'customToken' => null]);
        }

        $tenantKey = $this->publisher->tenantKey();
        // The stored identifier, not the request one: it is what the publisher writes to.
        $deviceKey = RealtimeFirebaseKeys::encode((string) $device->getDevice());
        $uid = 'device:' . $tenantKey . ':' . $deviceKey;
        if (strlen($uid) > 128) {
            $uid = 'device:' . hash('sha256', $uid);
        }

        return $this->answer([
            'enabled' => true,
            'databaseUrl' => $this->account->databaseUrl(),
            'path' => RealtimeFirebaseKeys::inboxPath($tenantKey, $deviceKey),
            'customToken' => $this->account->customToken($uid, ['tenant' => $tenantKey, 'device' => $deviceKey]),
        ]);
    }

    private function belongsToCaller(Device $device, People $people): bool
    {
        foreach ($this->entityManager->getRepository(DeviceConfig::class)->findBy(['device' => $device]) as $config) {
            $company = $config->getPeople();
            if ($company->getId() === $people->getId() || $this->peopleService->canAccessCompany($company, $people)) {
                return true;
            }
        }

        return false;
    }

    private function answer(array $body): JsonResponse
    {
        return new JsonResponse($body, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
