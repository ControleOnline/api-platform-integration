<?php

namespace ControleOnline\Service;

use Doctrine\ORM\EntityManagerInterface;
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
    ) {}

    /** @param list<int> $peopleIds */
    public function send(array $peopleIds, string $title, string $body, int $taskId): int
    {
        $sent = 0;
        foreach ($this->tokensByPlatform($peopleIds) as $token => $platform) {
            try {
                $this->fcm->sendNotificationToToken($token, $title, $body, [
                    'route' => 'TicketConversation',
                    'taskId' => (string) $taskId,
                ], [], $platform === 'web' ? ['link' => self::ticketUrl($taskId), 'tag' => 'conversation-' . $taskId] : []);
                $sent++;
            } catch (\Throwable $e) {
                $this->logger?->warning('Unable to send ticket push.', ['taskId' => $taskId, 'tokenHash' => hash('sha256', $token), 'error' => $e->getMessage()]);
            }
        }

        return $sent;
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
        $peopleIds = array_values(array_unique(array_filter(array_map('intval', $peopleIds))));
        if ($peopleIds === []) {
            return [];
        }
        $rows = $this->manager->getConnection()->fetchFirstColumn(
            "SELECT metadata FROM device WHERE metadata IS NOT NULL AND metadata LIKE '%peopleId%'"
        );
        $tokens = [];
        foreach ($rows as $raw) {
            $metadata = json_decode((string) $raw, true);
            foreach ((array) ($metadata['pushTokens'] ?? []) as $app) {
                foreach (['android', 'web'] as $platform) {
                    $entry = is_array($app) ? ($app[$platform] ?? null) : null;
                    $token = trim((string) ($entry['deviceToken'] ?? ''));
                    if ($token !== '' && in_array((int) ($entry['peopleId'] ?? 0), $peopleIds, true)) {
                        $tokens[(string) $token] = $platform;
                    }
                }
            }
        }

        return $tokens;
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
}
