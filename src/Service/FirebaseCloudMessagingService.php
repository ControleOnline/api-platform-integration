<?php

namespace ControleOnline\Service;

use GuzzleHttp\Client;
use Google\Auth\Credentials\ServiceAccountCredentials;

class FirebaseCloudMessagingService
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const FCM_ENDPOINT = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

    private ?string $accessToken = null;
    private int $accessTokenExpiresAt = 0;
    private ?array $serviceAccount = null;

    public function __construct(
        private string $projectId,
        private string $serviceAccountSource,
        private string $projectDir,
        // Key rotated by the api-community firebase-messaging-key workflow (base64 or raw JSON).
        private string $messagingServiceAccount = '',
    ) {}

    public function sendNotificationToToken(
        string $deviceToken,
        string $title,
        string $body,
        array $data = [],
        array $androidNotification = [],
        array $webPush = []
    ): array {
        $normalizedToken = trim($deviceToken);
        if ($normalizedToken === '') {
            throw new \InvalidArgumentException('Device token is required for FCM delivery.');
        }

        $payload = [
            'message' => [
                'token' => $normalizedToken,
                'notification' => [
                    'title' => trim($title),
                    'body' => trim($body),
                ],
                'data' => $this->normalizeDataPayload($data),
                'android' => [
                    'priority' => 'HIGH',
                    'notification' => array_replace(
                        [
                            'channel_id' => 'manager-orders-push-caixa-v1',
                            'sound' => 'caixa',
                            'default_sound' => false,
                        ],
                        array_filter(
                            $androidNotification,
                            static fn($value) => $value !== null && $value !== ''
                        ),
                    ),
                ],
            ],
        ];

        // Browser tokens (app-community#1766): page opened on click, and a tag so the browser replaces
        // (not duplicates) the alert the open tab already showed.
        $link = trim((string) ($webPush['link'] ?? ''));
        $tag = trim((string) ($webPush['tag'] ?? ''));
        if ($link !== '') {
            $payload['message']['webpush']['fcm_options'] = ['link' => $link];
        }
        if ($tag !== '') {
            $payload['message']['webpush']['notification'] = ['tag' => $tag, 'renotify' => true];
        }

        $response = $this->createHttpClient()->request(
            'POST',
            sprintf(self::FCM_ENDPOINT, $this->resolveProjectId()),
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getAccessToken(),
                    'Content-Type' => 'application/json; charset=UTF-8',
                ],
                'json' => $payload,
            ]
        );

        $bodyResponse = json_decode((string) $response->getBody(), true);

        return is_array($bodyResponse) ? $bodyResponse : [];
    }

    /**
     * Data-only message (no visible notification), high priority and short TTL: it wakes an app in the
     * background so it fetches work by itself, e.g. the print queue (api-platform-integration#586).
     */
    public function sendDataToToken(string $deviceToken, array $data, int $ttlSeconds = 120): array
    {
        $normalizedToken = trim($deviceToken);
        if ($normalizedToken === '') {
            throw new \InvalidArgumentException('Device token is required for FCM delivery.');
        }

        $response = $this->createHttpClient()->request(
            'POST',
            sprintf(self::FCM_ENDPOINT, $this->resolveProjectId()),
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getAccessToken(),
                    'Content-Type' => 'application/json; charset=UTF-8',
                ],
                'json' => [
                    'message' => [
                        'token' => $normalizedToken,
                        'data' => $this->normalizeDataPayload($data),
                        'android' => [
                            'priority' => 'HIGH',
                            'ttl' => max(0, $ttlSeconds) . 's',
                        ],
                    ],
                ],
            ]
        );

        $bodyResponse = json_decode((string) $response->getBody(), true);

        return is_array($bodyResponse) ? $bodyResponse : [];
    }

    private function createHttpClient(): Client
    {
        return new Client([
            'timeout' => 15,
        ]);
    }

    private function getAccessToken(): string
    {
        if (
            $this->accessToken &&
            $this->accessTokenExpiresAt > time()
        ) {
            return $this->accessToken;
        }

        $credentials = new ServiceAccountCredentials(
            self::FCM_SCOPE,
            $this->resolveServiceAccount()
        );

        $tokenData = $credentials->fetchAuthToken();
        $accessToken = trim((string) ($tokenData['access_token'] ?? ''));
        if ($accessToken === '') {
            throw new \RuntimeException('Unable to resolve Firebase access token.');
        }

        $expiresIn = max(60, (int) ($tokenData['expires_in'] ?? 3600));
        $this->accessToken = $accessToken;
        $this->accessTokenExpiresAt = time() + $expiresIn - 60;

        return $this->accessToken;
    }

    private function resolveServiceAccount(): array
    {
        if ($this->serviceAccount !== null) {
            return $this->serviceAccount;
        }

        // The rotation workflow only updates FIREBASE_MESSAGING_SERVICE_ACCOUNT and deletes old keys,
        // so it wins over the (possibly stale) file; invalid values fall back to the file.
        $fromEnv = $this->decodeMessagingServiceAccount($this->messagingServiceAccount);
        if ($fromEnv !== null) {
            return $this->serviceAccount = $fromEnv;
        }

        $source = trim($this->serviceAccountSource);
        if ($source === '') {
            throw new \RuntimeException('FIREBASE_SERVICE_ACCOUNT is not configured.');
        }

        $json = $this->readServiceAccountJson($source);
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid Firebase service account payload.');
        }

        $this->serviceAccount = $decoded;

        return $this->serviceAccount;
    }

    private function decodeMessagingServiceAccount(string $value): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $json = $value[0] === '{' ? $value : base64_decode($value, true);
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (
            !is_array($decoded)
            || trim((string) ($decoded['client_email'] ?? '')) === ''
            || trim((string) ($decoded['private_key'] ?? '')) === ''
        ) {
            return null;
        }

        return $decoded;
    }

    private function readServiceAccountJson(string $source): string
    {
        $candidates = [
            $source,
            $this->projectDir . DIRECTORY_SEPARATOR . ltrim($source, DIRECTORY_SEPARATOR),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && is_file($candidate)) {
                $content = file_get_contents($candidate);
                if (is_string($content) && trim($content) !== '') {
                    return $content;
                }
            }
        }

        if ($source !== '' && ($source[0] === '{' || $source[0] === '[')) {
            return $source;
        }

        if (is_string($source) && is_file($source)) {
            $content = file_get_contents($source);
            if (is_string($content) && trim($content) !== '') {
                return $content;
            }
        }

        throw new \RuntimeException(sprintf(
            'Unable to load Firebase service account from "%s".',
            $source
        ));
    }

    private function resolveProjectId(): string
    {
        $projectId = trim($this->projectId);
        if ($projectId !== '') {
            return $projectId;
        }

        $serviceAccount = $this->resolveServiceAccount();
        $projectId = trim((string) ($serviceAccount['project_id'] ?? ''));
        if ($projectId === '') {
            throw new \RuntimeException('Firebase project id is required.');
        }

        return $projectId;
    }

    private function normalizeDataPayload(array $data): array
    {
        $normalizedData = [];

        foreach ($data as $key => $value) {
            $normalizedKey = trim((string) $key);
            if ($normalizedKey === '') {
                continue;
            }

            if (is_bool($value)) {
                $normalizedData[$normalizedKey] = $value ? 'true' : 'false';
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $normalizedData[$normalizedKey] = trim((string) ($value ?? ''));
                continue;
            }

            $normalizedData[$normalizedKey] = json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        return $normalizedData;
    }
}
