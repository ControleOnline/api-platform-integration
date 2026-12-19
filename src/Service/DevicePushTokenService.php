<?php

namespace ControleOnline\Service;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Push token of the current device for the signed-in person
 * (api-platform-integration#375, ui-common#243).
 *
 * Same storage the senders already read (TicketPushService::tokenEntries,
 * ManagerOrderPushService, DeliveryOrderPushService):
 * device.metadata.pushTokens.<app>.<platform> = {deviceToken, peopleId, updatedAt}.
 * Works without company, admin link or device_config: only the device row.
 * The raw token never leaves this class except to the database; callers get
 * tokenHash (TicketPushService::tokenHash).
 */
class DevicePushTokenService
{
    public const PLATFORMS = ['android', 'web'];
    private const APP_PATTERN = '/^[a-z][a-z0-9_-]{1,39}$/';
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_:.\-]{16,4096}$/';
    private const DEVICE_MAX_LENGTH = 100;
    private const ALIAS_MAX_LENGTH = 100;

    public function __construct(private EntityManagerInterface $manager) {}

    /**
     * Validated input or an error code/message for a 422.
     *
     * @return array{app: string, platform: string, token: string, error: string, message: string}
     */
    public static function validate(array $payload, bool $requireToken = true): array
    {
        $app = mb_strtolower(trim((string) ($payload['app'] ?? '')));
        $platform = mb_strtolower(trim((string) ($payload['platform'] ?? '')));
        $token = trim((string) ($payload['token'] ?? ''));
        $result = ['app' => $app, 'platform' => $platform, 'token' => $token, 'error' => '', 'message' => ''];

        if (!preg_match(self::APP_PATTERN, $app)) {
            return ['error' => 'invalid_app', 'message' => 'App inválido: use a chave do app (ex.: manager, delivery).'] + $result;
        }
        if (!in_array($platform, self::PLATFORMS, true)) {
            return ['error' => 'invalid_platform', 'message' => 'Plataforma inválida: use android ou web.'] + $result;
        }
        if ($requireToken && !preg_match(self::TOKEN_PATTERN, $token)) {
            return ['error' => 'invalid_token', 'message' => 'Token de push ausente ou inválido.'] + $result;
        }

        return $result;
    }

    /** Device identifier ('' when it cannot be used as device.device). */
    public static function normalizeDevice(mixed $device): string
    {
        $device = trim((string) $device);

        return $device !== '' && mb_strlen($device) <= self::DEVICE_MAX_LENGTH ? $device : '';
    }

    /**
     * Stores the token on the device for the person and removes the same token
     * from every other device/entry, so one phone is never pushed twice nor in
     * the name of a person who signed out of it.
     *
     * @return array{updatedAt: string, removedElsewhere: int}
     */
    public function register(int $deviceId, string $app, string $platform, string $token, int $peopleId, ?string $alias = null): array
    {
        $connection = $this->manager->getConnection();
        $updatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        $removedElsewhere = 0;

        $connection->beginTransaction();
        try {
            $rows = $connection->fetchAllAssociative(
                'SELECT id, metadata FROM device WHERE id <> ? AND metadata LIKE ?',
                [$deviceId, '%' . $token . '%'],
            );
            foreach ($rows as $row) {
                $metadata = self::decode($row['metadata'] ?? null);
                [$cleaned, $removed] = self::withoutToken($metadata, $token);
                if ($removed > 0) {
                    $removedElsewhere += $removed;
                    $this->saveMetadata((int) $row['id'], $cleaned);
                }
            }

            $metadata = self::decode($connection->fetchOne('SELECT metadata FROM device WHERE id = ?', [$deviceId]));
            [$metadata, $removedHere] = self::withoutToken($metadata, $token, $app, $platform);
            $removedElsewhere += $removedHere;
            $metadata = self::withEntry($metadata, $app, $platform, $token, $peopleId, $updatedAt);
            $this->saveMetadata($deviceId, $metadata);

            $alias = trim((string) $alias);
            if ($alias !== '') {
                $connection->executeStatement(
                    'UPDATE device SET alias = ? WHERE id = ?',
                    [mb_substr($alias, 0, self::ALIAS_MAX_LENGTH), $deviceId],
                );
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return ['updatedAt' => $updatedAt, 'removedElsewhere' => $removedElsewhere];
    }

    /** Clears the entry of the device only when it belongs to the person (logout). */
    public function remove(int $deviceId, string $app, string $platform, int $peopleId): bool
    {
        $connection = $this->manager->getConnection();
        $metadata = self::decode($connection->fetchOne('SELECT metadata FROM device WHERE id = ?', [$deviceId]));
        $entry = $metadata['pushTokens'][$app][$platform] ?? null;
        if (!is_array($entry) || (int) ($entry['peopleId'] ?? 0) !== $peopleId || $peopleId <= 0) {
            return false;
        }
        $this->saveMetadata($deviceId, self::withoutEntry($metadata, $app, $platform));

        return true;
    }

    /**
     * Entries stored on the device, without the raw token.
     *
     * @return list<array{app: string, platform: string, mine: bool, tokenHash: string, updatedAt: string}>
     */
    public function status(int $deviceId, int $peopleId): array
    {
        $metadata = self::decode(
            $this->manager->getConnection()->fetchOne('SELECT metadata FROM device WHERE id = ?', [$deviceId])
        );

        return self::statusEntries($metadata, $peopleId);
    }

    /** @return list<array{app: string, platform: string, mine: bool, tokenHash: string, updatedAt: string}> */
    public static function statusEntries(array $metadata, int $peopleId): array
    {
        $entries = [];
        foreach ((array) ($metadata['pushTokens'] ?? []) as $app => $platforms) {
            if (!is_array($platforms)) {
                continue;
            }
            foreach (self::PLATFORMS as $platform) {
                $entry = $platforms[$platform] ?? null;
                $token = is_array($entry) ? trim((string) ($entry['deviceToken'] ?? '')) : '';
                if ($token === '') {
                    continue;
                }
                $entries[] = [
                    'app' => (string) $app,
                    'platform' => $platform,
                    'mine' => $peopleId > 0 && (int) ($entry['peopleId'] ?? 0) === $peopleId,
                    'tokenHash' => TicketPushService::tokenHash($token),
                    'updatedAt' => (string) ($entry['updatedAt'] ?? ''),
                ];
            }
        }

        return $entries;
    }

    public static function withEntry(array $metadata, string $app, string $platform, string $token, int $peopleId, string $updatedAt): array
    {
        $pushTokens = is_array($metadata['pushTokens'] ?? null) ? $metadata['pushTokens'] : [];
        $appTokens = is_array($pushTokens[$app] ?? null) ? $pushTokens[$app] : [];
        // peopleId as string: the apps compare it as text (ui-common webPush.js).
        $appTokens[$platform] = ['deviceToken' => $token, 'peopleId' => (string) $peopleId, 'updatedAt' => $updatedAt];
        $pushTokens[$app] = $appTokens;
        $metadata['pushTokens'] = $pushTokens;

        return $metadata;
    }

    public static function withoutEntry(array $metadata, string $app, string $platform): array
    {
        if (!is_array($metadata['pushTokens'][$app] ?? null)) {
            return $metadata;
        }
        unset($metadata['pushTokens'][$app][$platform]);
        if ($metadata['pushTokens'][$app] === []) {
            unset($metadata['pushTokens'][$app]);
        }
        if ($metadata['pushTokens'] === []) {
            unset($metadata['pushTokens']);
        }

        return $metadata;
    }

    /**
     * Removes every entry holding the token, except the given app/platform slot.
     *
     * @return array{0: array, 1: int} metadata and how many entries were removed
     */
    public static function withoutToken(array $metadata, string $token, ?string $keepApp = null, ?string $keepPlatform = null): array
    {
        $removed = 0;
        foreach ((array) ($metadata['pushTokens'] ?? []) as $app => $platforms) {
            if (!is_array($platforms)) {
                continue;
            }
            foreach ($platforms as $platform => $entry) {
                if ((string) $app === $keepApp && (string) $platform === $keepPlatform) {
                    continue;
                }
                if (is_array($entry) && trim((string) ($entry['deviceToken'] ?? '')) === $token) {
                    $metadata = self::withoutEntry($metadata, (string) $app, (string) $platform);
                    $removed++;
                }
            }
        }

        return [$metadata, $removed];
    }

    private static function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function saveMetadata(int $deviceId, array $metadata): void
    {
        $this->manager->getConnection()->executeStatement(
            'UPDATE device SET metadata = ? WHERE id = ?',
            [$metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $deviceId],
        );
    }
}
