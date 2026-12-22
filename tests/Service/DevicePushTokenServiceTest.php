<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\DevicePushTokenService;
use ControleOnline\Service\TicketPushService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Push token of the current device for the signed-in person (api-platform-integration#375). */
final class DevicePushTokenServiceTest extends TestCase
{
    private const TOKEN = 'fcm:APA91b-token_of.the-phone-0001';

    private Connection $connection;
    private DevicePushTokenService $service;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('No SQLite.');
        }
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE device (id INTEGER PRIMARY KEY AUTOINCREMENT, device TEXT UNIQUE, alias TEXT, metadata TEXT)');
        $this->connection->insert('device', ['id' => 131, 'device' => 'phone-luiz', 'metadata' => json_encode(['printer' => ['x' => 1]])]);
        // The same phone token left behind on an older device row and on a web slot.
        $this->connection->insert('device', ['id' => 132, 'device' => 'old-install', 'metadata' => json_encode([
            'pushTokens' => [
                'manager' => ['android' => ['deviceToken' => self::TOKEN, 'peopleId' => '99']],
                'crm' => ['web' => ['deviceToken' => 'browser-token-of-someone', 'peopleId' => '5']],
            ],
        ])]);
        $this->connection->insert('device', ['id' => 133, 'device' => 'empty-device']);

        $this->manager = $this->createStub(EntityManagerInterface::class);
        $this->manager->method('getConnection')->willReturn($this->connection);
        $this->service = new DevicePushTokenService($this->manager);
    }

    public function testValidation(): void
    {
        self::assertSame('invalid_app', DevicePushTokenService::validate(['app' => '', 'platform' => 'android', 'token' => self::TOKEN])['error']);
        self::assertSame('invalid_app', DevicePushTokenService::validate(['app' => 'man ager', 'platform' => 'android', 'token' => self::TOKEN])['error']);
        self::assertSame('invalid_platform', DevicePushTokenService::validate(['app' => 'manager', 'platform' => 'ios', 'token' => self::TOKEN])['error']);
        self::assertSame('invalid_token', DevicePushTokenService::validate(['app' => 'manager', 'platform' => 'android', 'token' => 'short'])['error']);
        self::assertSame('invalid_token', DevicePushTokenService::validate(['app' => 'manager', 'platform' => 'android', 'token' => "has space token 123456"])['error']);
        $ok = DevicePushTokenService::validate(['app' => ' Manager ', 'platform' => 'ANDROID', 'token' => self::TOKEN]);
        self::assertSame(['manager', 'android', self::TOKEN, ''], [$ok['app'], $ok['platform'], $ok['token'], $ok['error']]);
        self::assertSame('', DevicePushTokenService::validate(['app' => 'delivery', 'platform' => 'web'], false)['error']);
        self::assertSame('', DevicePushTokenService::normalizeDevice(str_repeat('x', 101)));
        self::assertSame('phone-luiz', DevicePushTokenService::normalizeDevice(' phone-luiz '));
    }

    public function testRegisterStoresForThePersonAndDeduplicatesTheToken(): void
    {
        $result = $this->service->register(131, 'manager', 'android', self::TOKEN, 7, 'Celular do Luiz');

        self::assertSame(1, $result['removedElsewhere']);
        $metadata = $this->metadata(131);
        self::assertSame(['x' => 1], $metadata['printer'], 'Other metadata is kept.');
        self::assertSame(self::TOKEN, $metadata['pushTokens']['manager']['android']['deviceToken']);
        self::assertSame('7', $metadata['pushTokens']['manager']['android']['peopleId']);
        self::assertSame($result['updatedAt'], $metadata['pushTokens']['manager']['android']['updatedAt']);
        self::assertSame('Celular do Luiz', $this->connection->fetchOne('SELECT alias FROM device WHERE id = 131'));

        $old = $this->metadata(132);
        self::assertArrayNotHasKey('manager', $old['pushTokens'], 'Token removed from the other device.');
        self::assertSame('browser-token-of-someone', $old['pushTokens']['crm']['web']['deviceToken'], 'Other tokens untouched.');

        // The senders read it as before (TicketPushService::tokenEntries).
        $push = new TicketPushService($this->manager, $this->createStub(\ControleOnline\Service\FirebaseCloudMessagingService::class));
        $entries = $push->tokenEntries([7]);
        self::assertCount(1, $entries);
        self::assertSame([131, 'phone-luiz', 'manager', 'android', self::TOKEN, 7], [
            $entries[0]['deviceId'], $entries[0]['device'], $entries[0]['app'], $entries[0]['platform'], $entries[0]['token'], $entries[0]['peopleId'],
        ]);
        self::assertSame([], $push->tokenEntries([99]));
    }

    public function testSameTokenMovesBetweenSlotsOfTheSameDeviceAndReRegisterIsIdempotent(): void
    {
        $this->service->register(133, 'crm', 'android', self::TOKEN, 7);
        $this->service->register(133, 'manager', 'android', self::TOKEN, 8);
        $this->service->register(133, 'manager', 'android', self::TOKEN, 8);

        $metadata = $this->metadata(133);
        self::assertSame(['manager'], array_keys($metadata['pushTokens']));
        self::assertSame('8', $metadata['pushTokens']['manager']['android']['peopleId']);
    }

    public function testRemoveOnlyClearsTheEntryOfThePerson(): void
    {
        $this->service->register(131, 'manager', 'android', self::TOKEN, 7);

        self::assertFalse($this->service->remove(131, 'manager', 'android', 8), 'Someone else cannot clear it.');
        self::assertFalse($this->service->remove(131, 'manager', 'web', 7));
        self::assertFalse($this->service->remove(133, 'manager', 'android', 7));
        self::assertTrue($this->service->remove(131, 'manager', 'android', 7));
        self::assertSame(['printer' => ['x' => 1]], $this->metadata(131));
        self::assertFalse($this->service->remove(131, 'manager', 'android', 7));
    }

    public function testStatusNeverReturnsTheRawToken(): void
    {
        $this->service->register(131, 'manager', 'android', self::TOKEN, 7);
        $this->connection->update('device', ['metadata' => json_encode(array_replace_recursive($this->metadata(131), [
            'pushTokens' => ['crm' => ['web' => ['deviceToken' => 'browser-token-of-person-8', 'peopleId' => 8, 'updatedAt' => '2026-12-01T00:00:00+00:00']]],
        ]))], ['id' => 131]);

        $entries = $this->service->status(131, 7);

        self::assertSame([
            ['app' => 'manager', 'platform' => 'android', 'mine' => true, 'tokenHash' => TicketPushService::tokenHash(self::TOKEN), 'phoneId' => ''],
            ['app' => 'crm', 'platform' => 'web', 'mine' => false, 'tokenHash' => TicketPushService::tokenHash('browser-token-of-person-8'), 'phoneId' => ''],
        ], array_map(static fn (array $e): array => array_diff_key($e, ['updatedAt' => 1]), $entries));
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $entries[0]['tokenHash']);
        self::assertStringNotContainsString(self::TOKEN, json_encode($entries));
        self::assertSame([], $this->service->status(133, 7));
    }

    /** api-platform-integration#420: the shared phone id rides along with the token. */
    public function testRegisterKeepsThePhoneIdOnlyWhenItIsAUuid(): void
    {
        $this->service->register(131, 'crm', 'android', self::TOKEN, 7, null, ' 6F1C2A4E-8B3D-4E5F-9A7B-1C2D3E4F5A6B ');
        self::assertSame('6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b', $this->metadata(131)['pushTokens']['crm']['android']['phoneId']);
        self::assertSame('6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b', $this->service->status(131, 7)[0]['phoneId']);

        $push = new TicketPushService($this->manager, $this->createStub(\ControleOnline\Service\FirebaseCloudMessagingService::class));
        self::assertSame('6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b', $push->tokenEntries([7])[0]['phoneId']);

        // An older app (no phoneId) or a bad value: the token is stored and the old phoneId goes away.
        $this->service->register(131, 'crm', 'android', self::TOKEN, 7, null, 'not-a-uuid');
        self::assertArrayNotHasKey('phoneId', $this->metadata(131)['pushTokens']['crm']['android']);
        self::assertSame(self::TOKEN, $this->metadata(131)['pushTokens']['crm']['android']['deviceToken']);
        self::assertSame('', $push->tokenEntries([7])[0]['phoneId']);
    }

    /** The CRM moves from the shared "manager" key to its own "crm" key on the same device row. */
    public function testMovingToTheOwnAppKeyDropsTheOldManagerEntryOfTheSameToken(): void
    {
        $this->service->register(133, 'manager', 'android', self::TOKEN, 7);
        $result = $this->service->register(133, 'crm', 'android', self::TOKEN, 7, null, '6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b');

        self::assertSame(1, $result['removedElsewhere']);
        self::assertSame(['crm'], array_keys($this->metadata(133)['pushTokens']));
    }

    public function testForgetTokenDropsOnlyThatTokenFromTheDevice(): void
    {
        $this->service->register(131, 'crm', 'android', self::TOKEN, 7);

        self::assertSame(1, $this->service->forgetToken(132, 'browser-token-of-someone'));
        self::assertSame(0, $this->service->forgetToken(132, 'browser-token-of-someone'));
        self::assertSame(1, $this->service->forgetToken(131, self::TOKEN));
        self::assertSame(['printer' => ['x' => 1]], $this->metadata(131));
    }

    public function testNormalizePhoneId(): void
    {
        self::assertSame('6f1c2a4e-8b3d-4e5f-9a7b-1c2d3e4f5a6b', DevicePushTokenService::normalizePhoneId('6F1C2A4E-8B3D-4E5F-9A7B-1C2D3E4F5A6B'));
        self::assertSame('', DevicePushTokenService::normalizePhoneId(null));
        self::assertSame('', DevicePushTokenService::normalizePhoneId(['x']));
        self::assertSame('', DevicePushTokenService::normalizePhoneId('6f1c2a4e8b3d4e5f9a7b1c2d3e4f5a6b'));
    }

    private function metadata(int $id): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT metadata FROM device WHERE id = ?', [$id]), true) ?? [];
    }
}
