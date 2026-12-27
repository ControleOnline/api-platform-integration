<?php

namespace ControleOnline\Service;

use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends a request push to every device a person is signed in on. The app stores the signed-in
 * person next to the FCM token: metadata.pushTokens.<app>.<android|web>.{deviceToken, peopleId}.
 * Browser tokens (web, app-community#1766) get the link of the request (env TICKET_URL, {id}).
 *
 * One app per phone (api-platform-integration#420): android entries of the same person that carry
 * the same phoneId are the same phone (Gestor and CRM side by side), so only one of them gets the
 * push, picked by the task type (APP_ORDER). Android entries stored on the same device row are the
 * same phone too, even when one app has no phoneId yet (app-community#2182). Other entries without
 * phoneId (older apps) and web entries are sent as before.
 *
 * A queued warning is shown once (app-community#2182): each phone/browser that got it is remembered
 * by the delivery key of the message, so a retry or redelivery skips it. Android pushes carry the
 * tag of the request, so a new message of the same request replaces its notification.
 */
class TicketPushService
{
    /**
     * Which app gets a request push on a phone with more than one, per task type (Luiz Kim, 21/12):
     * commercial requests live in the CRM, support (and AI/triage contacts) in the Gestor. The next
     * app is the fallback when the first is not on the phone or FCM says its token is gone. Apps not
     * listed go after these. To move support to the SERVICE app later, change its line here.
     */
    public const APP_ORDER = [
        'relationship' => ['crm', 'manager'],
        'support' => ['manager', 'crm'],
        'ia' => ['manager', 'crm'],
        'triage' => ['manager', 'crm'],
    ];
    private const DEFAULT_APP_ORDER = ['manager', 'crm'];

    /** How long a delivered warning is remembered; Messenger redelivers a stuck message every hour. */
    private const DELIVERED_TTL = 172800;

    public function __construct(
        private EntityManagerInterface $manager,
        private FirebaseCloudMessagingService $fcm,
        private ?LoggerInterface $logger = null,
        private ?NotificationRecipientPreferencesService $preferences = null,
        private ?DevicePushTokenService $pushTokens = null,
        private ?CacheItemPoolInterface $deliveries = null,
    ) {}

    /**
     * Only to recipients whose saved preferences keep this type on push
     * (api-platform-integration#375): "ticket" for new request/answer,
     * "ticketEscalation" for the AI resume escalation. $taskType (relationship, support...) picks
     * the app on a phone with more than one (APP_ORDER). $deliveryKey is the same on every retry of
     * one queued warning: a phone or browser that already got it is skipped ('' = no memory).
     *
     * @param list<int> $peopleIds
     */
    public function send(array $peopleIds, string $title, string $body, int $taskId, string $type = 'ticket', string $taskType = '', string $deliveryKey = ''): int
    {
        if ($this->preferences !== null) {
            $before = array_values(array_unique(array_filter(array_map('intval', $peopleIds))));
            $peopleIds = $this->preferences->filterPeople($before, $type, 'push');
            if (count($peopleIds) !== count($before)) {
                $this->logger?->info('Ticket push skipped for recipients with this notification turned off.', [
                    'taskId' => $taskId,
                    'type' => $type,
                    'skippedPeopleIds' => array_values(array_diff($before, $peopleIds)),
                ]);
            }
        }
        if ($peopleIds === []) {
            return 0;
        }
        $data = ['route' => 'TicketConversation', 'taskId' => (string) $taskId];
        $tag = 'conversation-' . $taskId;
        $web = ['link' => self::ticketUrl($taskId), 'tag' => $tag];
        $sent = 0;
        foreach (self::deliveryGroups($this->tokenEntries($peopleIds), $taskType) as $group) {
            $memory = $this->deliveredItem($deliveryKey, $group);
            if ($memory?->isHit()) {
                $this->logger?->info('Ticket push already delivered to this phone/browser; retry skipped.', [
                    'taskId' => $taskId,
                    'peopleId' => $group[0]['peopleId'],
                    'apps' => array_column($group, 'app'),
                ]);
                continue;
            }
            foreach ($group as $index => $entry) {
                $result = $this->deliver([$entry['token'] => $entry['platform']], $title, $body, $data, $web, ['tag' => $tag])[0];
                if ($result['ok']) {
                    $sent++;
                    $this->rememberDelivered($memory);
                    if (count($group) > 1) {
                        $this->logger?->info('Ticket push sent to one app of the phone.', [
                            'taskId' => $taskId,
                            'taskType' => $taskType,
                            'peopleId' => $entry['peopleId'],
                            'phoneId' => $entry['phoneId'],
                            'app' => $entry['app'],
                            'skippedApps' => array_column(array_slice($group, $index + 1), 'app'),
                        ]);
                    }
                    break;
                }
                $this->logger?->warning('Unable to send ticket push.', [
                    'taskId' => $taskId,
                    'tokenHash' => $result['tokenHash'],
                    'app' => $entry['app'],
                    'phoneId' => $entry['phoneId'],
                    'error' => $result['error'],
                ]);
                // A dead token of a phone group is dropped; the next app of the phone is tried right away.
                if ($entry['phoneId'] !== '' && self::isGoneToken($result['error'])) {
                    $this->pushTokens?->forgetToken($entry['deviceId'], $entry['token']);
                }
            }
        }

        return $sent;
    }

    /** Apps in the order a request push tries them on one phone. */
    public static function appOrder(string $taskType): array
    {
        return self::APP_ORDER[mb_strtolower(trim($taskType))] ?? self::DEFAULT_APP_ORDER;
    }

    /**
     * Delivery attempts: each group is tried in order until one entry is delivered. Android entries
     * of the same person that share a phoneId or a device row form one group (app-community#2182:
     * the Gestor may still have no phoneId while the CRM on the same row has one), ordered by
     * appOrder (unlisted apps last, newest first); every other entry (web, or android alone on its
     * row without phoneId) is a group of its own, as before. A token is sent once even if it shows
     * up in more than one entry.
     *
     * @param list<array{deviceId: int, device: string, app: string, platform: string, token: string, peopleId: int, updatedAt: string, phoneId: string}> $entries
     * @return list<non-empty-list<array{deviceId: int, device: string, app: string, platform: string, token: string, peopleId: int, updatedAt: string, phoneId: string}>>
     */
    public static function deliveryGroups(array $entries, string $taskType): array
    {
        $unique = [];
        foreach ($entries as $entry) {
            if (!isset($unique[$entry['token']])) {
                $unique[$entry['token']] = $entry + ['phoneId' => ''];
            }
        }
        $unique = array_values($unique);

        // Union-find over the phone keys: entries linked by a phoneId or by a device row are one phone.
        $parent = [];
        $find = static function (string $key) use (&$parent): string {
            while ($parent[$key] !== $key) {
                $key = $parent[$key] = $parent[$parent[$key]];
            }

            return $key;
        };
        $rootOf = [];
        foreach ($unique as $index => $entry) {
            $keys = ['token:' . $entry['token']];
            if ($entry['platform'] === 'android') {
                $phoneId = (string) $entry['phoneId'];
                if ($phoneId !== '') {
                    $keys[] = 'phone:' . $entry['peopleId'] . ':' . $phoneId;
                }
                if ((int) $entry['deviceId'] > 0) {
                    $keys[] = 'row:' . $entry['peopleId'] . ':' . (int) $entry['deviceId'];
                }
            }
            foreach ($keys as $key) {
                $parent[$key] ??= $key;
                $parent[$find($key)] = $find($keys[0]);
            }
            $rootOf[$index] = $keys[0];
        }
        $groups = [];
        foreach ($unique as $index => $entry) {
            $groups[$find($rootOf[$index])][] = $entry;
        }
        $order = array_flip(self::appOrder($taskType));
        foreach ($groups as &$group) {
            usort($group, static fn (array $a, array $b): int => [$order[$a['app']] ?? PHP_INT_MAX, $b['updatedAt'], $a['app']]
                <=> [$order[$b['app']] ?? PHP_INT_MAX, $a['updatedAt'], $b['app']]);
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * Cache entry that remembers this warning reached this phone/browser (app-community#2182), or
     * null without a key or a cache. A cache failure never blocks the push.
     *
     * @param non-empty-list<array{deviceId: int, platform: string, token: string, peopleId: int}> $group
     */
    private function deliveredItem(string $deliveryKey, array $group): ?\Psr\Cache\CacheItemInterface
    {
        if ($deliveryKey === '' || $this->deliveries === null) {
            return null;
        }
        try {
            return $this->deliveries->getItem(self::deliveredCacheKey($deliveryKey, $group));
        } catch (\Throwable $e) {
            $this->logger?->warning('Ticket push delivery memory unavailable.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function rememberDelivered(?\Psr\Cache\CacheItemInterface $memory): void
    {
        if ($memory === null) {
            return;
        }
        try {
            $this->deliveries?->save($memory->set(true)->expiresAfter(self::DELIVERED_TTL));
        } catch (\Throwable $e) {
            $this->logger?->warning('Unable to remember a delivered ticket push.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * PSR-6 safe key (no reserved characters) for one warning on one phone/browser. A phone is named
     * by its person and device rows, not its tokens, so a token dropped between retries (dead token,
     * next app tried) does not make the same phone look new.
     *
     * @param non-empty-list<array{deviceId: int, platform: string, token: string, peopleId: int}> $group
     */
    public static function deliveredCacheKey(string $deliveryKey, array $group): string
    {
        $names = array_map(
            static fn (array $entry): string => $entry['platform'] === 'android' && (int) $entry['deviceId'] > 0
                ? 'p' . (int) $entry['peopleId'] . ':d' . (int) $entry['deviceId']
                : 't' . $entry['token'],
            $group,
        );
        $names = array_values(array_unique($names));
        sort($names);

        return 'ticket_push_' . hash('sha256', $deliveryKey . '|' . implode('|', $names));
    }

    /** FCM says the token will never work again (app uninstalled, data cleared, token rotated). */
    public static function isGoneToken(string $error): bool
    {
        return (bool) preg_match('/\b(UNREGISTERED|NOT_FOUND)\b|^HTTP 404\b/', $error);
    }

    /**
     * One FCM call per token; never throws. The web options (link, tag) only go to browser tokens,
     * the android options (tag) only to phone tokens.
     *
     * @param array<string, string> $tokens token => platform (android|web)
     * @param array<string, string> $data
     * @param array{link?: ?string, tag?: ?string} $web
     * @param array{tag?: ?string} $android
     * @return list<array{tokenHash: string, platform: string, ok: bool, response: string, error: string}>
     */
    public function deliver(array $tokens, string $title, string $body, array $data, array $web = [], array $android = []): array
    {
        $results = [];
        foreach ($tokens as $token => $platform) {
            $token = (string) $token;
            $result = ['tokenHash' => self::tokenHash($token), 'platform' => $platform, 'ok' => false, 'response' => '', 'error' => ''];
            try {
                $response = $this->fcm->sendNotificationToToken(
                    $token,
                    $title,
                    $body,
                    $data,
                    $platform === 'android' ? array_filter($android) : [],
                    $platform === 'web' ? array_filter($web) : [],
                );
                $result['ok'] = true;
                $result['response'] = (string) ($response['name'] ?? json_encode($response));
            } catch (\Throwable $e) {
                $result['error'] = self::fcmError($e);
            }
            $results[] = $result;
        }

        return $results;
    }

    /**
     * @param list<int> $peopleIds
     * @return list<string>
     */
    public function tokensFor(array $peopleIds): array
    {
        return array_keys($this->tokensByPlatform($peopleIds));
    }

    /**
     * @param list<int> $peopleIds
     * @return array<string, string> token => platform (android|web)
     */
    public function tokensByPlatform(array $peopleIds): array
    {
        $tokens = [];
        foreach ($this->tokenEntries($peopleIds) as $entry) {
            $tokens[$entry['token']] = $entry['platform'];
        }

        return $tokens;
    }

    /**
     * Every push token stored for the people, with where it came from (device row, app, platform).
     *
     * @param list<int> $peopleIds
     * @return list<array{deviceId: int, device: string, app: string, platform: string, token: string, peopleId: int, updatedAt: string, phoneId: string}>
     */
    public function tokenEntries(array $peopleIds): array
    {
        $peopleIds = array_values(array_unique(array_filter(array_map('intval', $peopleIds))));
        if ($peopleIds === []) {
            return [];
        }
        $rows = $this->manager->getConnection()->fetchAllAssociative(
            "SELECT id, device, metadata FROM device WHERE metadata IS NOT NULL AND metadata LIKE '%peopleId%'"
        );
        $entries = [];
        foreach ($rows as $row) {
            $metadata = json_decode((string) ($row['metadata'] ?? ''), true);
            foreach ((array) ($metadata['pushTokens'] ?? []) as $appKey => $app) {
                foreach (['android', 'web'] as $platform) {
                    $entry = is_array($app) ? ($app[$platform] ?? null) : null;
                    $token = trim((string) ($entry['deviceToken'] ?? ''));
                    $peopleId = (int) ($entry['peopleId'] ?? 0);
                    if ($token !== '' && in_array($peopleId, $peopleIds, true)) {
                        $entries[] = [
                            'deviceId' => (int) ($row['id'] ?? 0),
                            'device' => (string) ($row['device'] ?? ''),
                            'app' => (string) $appKey,
                            'platform' => $platform,
                            'token' => $token,
                            'peopleId' => $peopleId,
                            'updatedAt' => (string) ($entry['updatedAt'] ?? ''),
                            'phoneId' => (string) ($entry['phoneId'] ?? ''),
                        ];
                    }
                }
            }
        }

        return $entries;
    }

    /** Short fingerprint to tell tokens apart in logs and console output without exposing them. */
    public static function tokenHash(string $token): string
    {
        return substr(hash('sha256', $token), 0, 12);
    }

    public static function ticketUrl(int $taskId): ?string
    {
        $base = $_SERVER['TICKET_URL'] ?? $_ENV['TICKET_URL'] ?? getenv('TICKET_URL');
        $base = is_string($base) ? trim($base) : '';
        if ($base === '') {
            return null;
        }

        return str_contains($base, '{id}') ? str_replace('{id}', (string) $taskId, $base) : rtrim($base, '/') . '/' . $taskId;
    }

    /** FCM answer of a failed call: HTTP status, FCM error code (UNREGISTERED, SENDER_ID_MISMATCH...) and message. */
    private static function fcmError(\Throwable $e): string
    {
        if ($e instanceof RequestException && $e->getResponse()) {
            $response = $e->getResponse();
            $json = json_decode((string) $response->getBody(), true);
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];
            $code = '';
            foreach ((array) ($error['details'] ?? []) as $detail) {
                if (is_array($detail) && !empty($detail['errorCode'])) {
                    $code = (string) $detail['errorCode'];
                }
            }

            return trim(sprintf('HTTP %d %s %s', $response->getStatusCode(), $code ?: (string) ($error['status'] ?? ''), (string) ($error['message'] ?? '')));
        }

        return $e::class . ': ' . mb_substr($e->getMessage(), 0, 300);
    }
}
