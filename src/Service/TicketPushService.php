<?php

namespace ControleOnline\Service;

use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Sends a request push to every device a person is signed in on. The app stores the signed-in
 * person next to the FCM token: metadata.pushTokens.<app>.<android|web>.{deviceToken, peopleId}.
 * Browser tokens (web, app-community#1766) get the link of the request (env TICKET_URL, {id}).
 */
class TicketPushService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private FirebaseCloudMessagingService $fcm,
        private ?LoggerInterface $logger = null,
        private ?NotificationRecipientPreferencesService $preferences = null,
    ) {}

    /**
     * Only to recipients whose saved preferences keep this type on push
     * (api-platform-integration#375): "ticket" for new request/answer,
     * "ticketEscalation" for the AI resume escalation.
     *
     * @param list<int> $peopleIds
     */
    public function send(array $peopleIds, string $title, string $body, int $taskId, string $type = 'ticket'): int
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
        $results = $this->deliver(
            $this->tokensByPlatform($peopleIds),
            $title,
            $body,
            ['route' => 'TicketConversation', 'taskId' => (string) $taskId],
            ['link' => self::ticketUrl($taskId), 'tag' => 'conversation-' . $taskId],
        );
        $sent = 0;
        foreach ($results as $result) {
            if ($result['ok']) {
                $sent++;
            } else {
                $this->logger?->warning('Unable to send ticket push.', ['taskId' => $taskId, 'tokenHash' => $result['tokenHash'], 'error' => $result['error']]);
            }
        }

        return $sent;
    }

    /**
     * One FCM call per token; never throws. The web options (link, tag) only go to browser tokens.
     *
     * @param array<string, string> $tokens token => platform (android|web)
     * @param array<string, string> $data
     * @param array{link?: ?string, tag?: ?string} $web
     * @return list<array{tokenHash: string, platform: string, ok: bool, response: string, error: string}>
     */
    public function deliver(array $tokens, string $title, string $body, array $data, array $web = []): array
    {
        $results = [];
        foreach ($tokens as $token => $platform) {
            $token = (string) $token;
            $result = ['tokenHash' => self::tokenHash($token), 'platform' => $platform, 'ok' => false, 'response' => '', 'error' => ''];
            try {
                $response = $this->fcm->sendNotificationToToken($token, $title, $body, $data, [], $platform === 'web' ? array_filter($web) : []);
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
     * @return list<array{deviceId: int, device: string, app: string, platform: string, token: string, peopleId: int, updatedAt: string}>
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
