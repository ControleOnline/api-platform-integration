<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Controller\Notification;

use ControleOnline\Controller\Notification\PushTokenController;
use ControleOnline\Entity\Device;
use ControleOnline\Entity\People;
use ControleOnline\Service\DevicePushTokenService;
use ControleOnline\Service\DeviceService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * PUT/DELETE /notifications/push-token and GET /notifications/push-status
 * (api-platform-integration#375, ui-common#243). Needs the framework classes
 * and the common/people entities, so it runs with the whole API, not in the
 * module's lightweight CI step.
 */
final class PushTokenControllerTest extends TestCase
{
    private const TOKEN = 'fcm:APA91b-token_of.the-phone-0001';

    private Connection $connection;
    private array $logs = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite') || !class_exists(\Symfony\Bundle\FrameworkBundle\Controller\AbstractController::class)) {
            self::markTestSkipped('Needs SQLite and the Symfony framework.');
        }
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE device (id INTEGER PRIMARY KEY AUTOINCREMENT, device TEXT UNIQUE, alias TEXT, metadata TEXT)');
        $this->connection->insert('device', ['id' => 131, 'device' => 'phone-luiz']);
        $this->connection->insert('device', ['id' => 140, 'device' => 'other-phone', 'metadata' => json_encode([
            'pushTokens' => ['manager' => ['android' => ['deviceToken' => self::TOKEN, 'peopleId' => '99']]],
        ])]);
    }

    public function testRegisterStatusAndRemoveForTheSignedInPerson(): void
    {
        $controller = $this->controller(7);

        $put = $this->json($controller->register($this->request('PUT', [
            'app' => 'manager', 'platform' => 'android', 'token' => self::TOKEN, 'device' => 'phone-luiz', 'peopleId' => 1,
        ])));
        self::assertSame(200, $put['status']);
        self::assertSame(true, $put['body']['registered']);
        self::assertSame(131, $put['body']['deviceEntityId']);
        self::assertSame(['manager', 'android'], [$put['body']['app'], $put['body']['platform']]);
        self::assertSame(substr(hash('sha256', self::TOKEN), 0, 12), $put['body']['tokenHash']);
        self::assertNotEmpty($put['body']['updatedAt']);
        // peopleId always from the session, never from the body; token left the other device.
        self::assertSame('7', $this->metadata(131)['pushTokens']['manager']['android']['peopleId']);
        self::assertArrayNotHasKey('pushTokens', $this->metadata(140));
        self::assertStringNotContainsString(self::TOKEN, json_encode($put['body']) . json_encode($this->logs));

        // Header DEVICE works when the body has no device.
        $status = $this->json($controller->status($this->request('GET', [], ['DEVICE' => 'phone-luiz'])));
        self::assertSame(200, $status['status']);
        self::assertSame(131, $status['body']['deviceEntityId']);
        self::assertTrue($status['body']['registeredForMe']);
        self::assertSame([['app' => 'manager', 'platform' => 'android', 'mine' => true, 'tokenHash' => $put['body']['tokenHash'], 'updatedAt' => $put['body']['updatedAt'], 'phoneId' => '']], $status['body']['entries']);
        self::assertStringNotContainsString(self::TOKEN, json_encode($status['body']));

        // Someone else on the same phone sees it as not theirs and cannot remove it.
        $other = $this->controller(8);
        self::assertFalse($this->json($other->status($this->request('GET', [], ['DEVICE' => 'phone-luiz'])))['body']['registeredForMe']);
        self::assertSame(['removed' => false], $this->json($other->remove($this->request('DELETE', ['app' => 'manager', 'platform' => 'android', 'device' => 'phone-luiz'])))['body']);

        // Query string works for DELETE (logout).
        $delete = $this->json($controller->remove(Request::create('/notifications/push-token?app=manager&platform=android&device=phone-luiz', 'DELETE')));
        self::assertSame(['removed' => true], $delete['body']);
        self::assertSame(['deviceEntityId' => 131, 'entries' => [], 'registeredForMe' => false],
            $this->json($controller->status(Request::create('/notifications/push-status?device=phone-luiz', 'GET')))['body']);
    }

    public function testRegisterKeepsOnlyAValidPhoneId(): void
    {
        $controller = $this->controller(7);
        $phoneId = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $put = $this->json($controller->register($this->request('PUT', [
            'app' => 'crm', 'platform' => 'android', 'token' => self::TOKEN, 'device' => 'phone-luiz', 'phoneId' => strtoupper($phoneId),
        ])));
        self::assertSame(200, $put['status']);
        self::assertSame($phoneId, $put['body']['phoneId']);
        self::assertSame($phoneId, $this->metadata(131)['pushTokens']['crm']['android']['phoneId']);
        $status = $this->json($controller->status($this->request('GET', [], ['DEVICE' => 'phone-luiz'])));
        self::assertSame($phoneId, $status['body']['entries'][0]['phoneId']);

        // Anything that is not a UUID is dropped instead of stored (api-platform-integration#420).
        $put = $this->json($controller->register($this->request('PUT', [
            'app' => 'crm', 'platform' => 'android', 'token' => self::TOKEN, 'device' => 'phone-luiz', 'phoneId' => 'not-a-phone-id',
        ])));
        self::assertSame('', $put['body']['phoneId']);
        self::assertArrayNotHasKey('phoneId', $this->metadata(131)['pushTokens']['crm']['android']);
    }

    public function testUnknownDeviceIsCreatedOnPutButNotOnGet(): void
    {
        $controller = $this->controller(7);

        $status = $this->json($controller->status(Request::create('/notifications/push-status?device=smoke-push-1', 'GET')));
        self::assertSame(['deviceEntityId' => null, 'entries' => [], 'registeredForMe' => false], $status['body']);
        self::assertFalse($this->connection->fetchOne("SELECT id FROM device WHERE device = 'smoke-push-1'"));

        $put = $this->json($controller->register($this->request('PUT', ['app' => 'delivery', 'platform' => 'android', 'token' => self::TOKEN], ['DEVICE' => 'smoke-push-1'])));
        self::assertSame(200, $put['status']);
        self::assertSame((int) $this->connection->fetchOne("SELECT id FROM device WHERE device = 'smoke-push-1'"), $put['body']['deviceEntityId']);
    }

    public function testClearErrors(): void
    {
        $controller = $this->controller(7);
        $cases = [
            [['app' => 'manager', 'platform' => 'android', 'token' => self::TOKEN], 'device_not_identified'],
            [['app' => '', 'platform' => 'android', 'token' => self::TOKEN, 'device' => 'x'], 'invalid_app'],
            [['app' => 'manager', 'platform' => 'ios', 'token' => self::TOKEN, 'device' => 'x'], 'invalid_platform'],
            [['app' => 'manager', 'platform' => 'android', 'token' => '', 'device' => 'x'], 'invalid_token'],
        ];
        foreach ($cases as [$body, $error]) {
            $response = $this->json($controller->register($this->request('PUT', $body)));
            self::assertSame([422, $error], [$response['status'], $response['body']['error']]);
        }
        self::assertSame(422, $controller->status(Request::create('/notifications/push-status', 'GET'))->getStatusCode());
        self::assertSame('invalid_platform', $this->json($controller->remove($this->request('DELETE', ['app' => 'manager', 'device' => 'x'])))['body']['error']);

        self::assertSame(401, $this->controller(null)->register($this->request('PUT', ['app' => 'manager']))->getStatusCode());
    }

    private function controller(?int $peopleId): PushTokenController
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Device => $this->device((string) $criteria['device']));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($this->connection);
        $em->method('getRepository')->willReturn($repository);

        $deviceService = $this->getMockBuilder(DeviceService::class)->disableOriginalConstructor()->onlyMethods(['discoveryDevice'])->getMock();
        $deviceService->method('discoveryDevice')->willReturnCallback(function (string $identifier): Device {
            $this->connection->executeStatement('INSERT OR IGNORE INTO device (device) VALUES (?)', [$identifier]);

            return $this->device($identifier);
        });

        $tokenStorage = $this->createStub(TokenStorageInterface::class);
        if ($peopleId !== null) {
            $people = $this->createStub(People::class);
            $people->method('getId')->willReturn($peopleId);
            $user = new class($people) implements UserInterface {
                public function __construct(private People $people) {}
                public function getPeople(): People { return $this->people; }
                public function getRoles(): array { return ['ROLE_HUMAN']; }
                public function eraseCredentials(): void {}
                public function getUserIdentifier(): string { return 'person'; }
            };
            $token = $this->createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            $tokenStorage->method('getToken')->willReturn($token);
        }

        $logger = new class($this->logs) extends AbstractLogger {
            public function __construct(private array &$logs) {}
            public function log($level, \Stringable|string $message, array $context = []): void { $this->logs[] = [$message, $context]; }
        };

        return new PushTokenController($em, $tokenStorage, $deviceService, new DevicePushTokenService($em), $logger);
    }

    private function device(string $identifier): ?Device
    {
        $row = $this->connection->fetchAssociative('SELECT id, device FROM device WHERE device = ?', [$identifier]);
        if (!$row) {
            return null;
        }
        $device = new Device();
        $device->setDevice($row['device']);
        (new \ReflectionProperty(Device::class, 'id'))->setValue($device, (int) $row['id']);

        return $device;
    }

    private function request(string $method, array $body, array $headers = []): Request
    {
        $request = Request::create('/notifications/push-token', $method, [], [], [], [], json_encode($body));
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    /** @return array{status: int, body: array} */
    private function json(JsonResponse $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    private function metadata(int $id): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT metadata FROM device WHERE id = ?', [$id]), true) ?? [];
    }
}
