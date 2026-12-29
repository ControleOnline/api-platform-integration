<?php

namespace ControleOnline\Integration\Tests\Controller;

use ControleOnline\Controller\Realtime\FirebaseRealtimeController;
use ControleOnline\Entity\Device;
use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RealtimeFirebase\FirebaseMessagingAccount;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebasePublisher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

final class FirebaseRealtimeControllerTest extends TestCase
{
    public function testDeviceOfTheCallerCompanyGetsPathAndToken(): void
    {
        $response = $this->call(true, true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'enabled' => true,
            'databaseUrl' => 'https://db.example',
            'path' => 'tenants/tenant/devices/dev~2E1/inbox',
            'customToken' => 'token:tenant:dev~2E1',
        ], json_decode($response->getContent(), true));
    }

    public function testDeviceOfAnotherCompanyIsNotFound(): void
    {
        self::assertSame(404, $this->call(false, true)->getStatusCode());
    }

    public function testFlagOffReturnsNoToken(): void
    {
        $body = json_decode($this->call(true, false)->getContent(), true);

        self::assertFalse($body['enabled']);
        self::assertNull($body['customToken']);
    }

    private function call(bool $canAccess, bool $enabled): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $caller = $this->createStub(People::class);
        $caller->method('getId')->willReturn(1);
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(2);
        $device = $this->createStub(Device::class);
        $device->method('getId')->willReturn(9);
        $device->method('getDevice')->willReturn('dev.1');
        $config = $this->createStub(DeviceConfig::class);
        $config->method('getPeople')->willReturn($company);

        $devices = $this->createStub(EntityRepository::class);
        $devices->method('findOneBy')->willReturn($device);
        $configs = $this->createStub(EntityRepository::class);
        $configs->method('findBy')->willReturn([$config]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnCallback(
            static fn (string $class) => $class === Device::class ? $devices : $configs
        );

        $user = $this->createStub(User::class);
        $user->method('getPeople')->willReturn($caller);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $storage = $this->createStub(TokenStorageInterface::class);
        $storage->method('getToken')->willReturn($token);

        $people = $this->createStub(PeopleService::class);
        $people->method('canAccessCompany')->willReturn($canAccess);
        $account = $this->createStub(FirebaseMessagingAccount::class);
        $account->method('isConfigured')->willReturn(true);
        $account->method('databaseUrl')->willReturn('https://db.example');
        $account->method('customToken')->willReturnCallback(
            static fn (string $uid, array $claims): string => 'token:' . $claims['tenant'] . ':' . $claims['device']
        );
        $publisher = $this->createStub(RealtimeFirebasePublisher::class);
        $publisher->method('enabledDeviceIds')->willReturn($enabled ? [9] : []);
        $publisher->method('tenantKey')->willReturn('tenant');

        return (new FirebaseRealtimeController($manager, $storage, $people, $account, $publisher))(
            new Request(['device' => 'dev.1'])
        );
    }
}
