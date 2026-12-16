<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * WhatsApp-like feedback for the customer (app-community#1783): the message he sent shows as read (blue
 * ticks) and "digitando..." appears while the AI prepares the answer. Meta Cloud API: one call marks
 * the message read with a typing indicator (shown up to ~25 s or until the answer is sent).
 * Best effort: failures are only logged. Meta does not send the customer's own typing/recording.
 */
class WhatsAppTypingService
{
    private ClientInterface $http;

    public function __construct(
        ?ClientInterface $http = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->http = $http ?? new Client(['timeout' => 5, 'http_errors' => false]);
    }

    public function readAndTyping(Connection $connection, string $wamid): bool
    {
        $wamid = trim($wamid);
        if ($wamid === '' || !method_exists($connection, 'isOfficialWhatsApp') || !$connection->isOfficialWhatsApp()) {
            return false;
        }
        $config = method_exists($connection, 'getChannelConfigArray') ? $connection->getChannelConfigArray() : [];
        $token = (string) ($config['access_token'] ?? $config['accessToken'] ?? '');
        $phoneNumberId = (string) ($config['phone_number_id'] ?? $config['phoneNumberId'] ?? '');
        if ($token === '' || $phoneNumberId === '') {
            return false;
        }
        $url = rtrim((string) ($config['graph_host'] ?? 'https://graph.facebook.com'), '/') . '/'
            . (string) ($config['api_version'] ?? $config['apiVersion'] ?? 'v22.0') . '/' . $phoneNumberId . '/messages';
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'json' => self::payload($wamid),
            ]);
            if ($response->getStatusCode() >= 300) {
                $this->logger?->notice('WhatsApp typing indicator refused.', ['status' => $response->getStatusCode()]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger?->notice('WhatsApp typing indicator failed.', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** @return array<string, mixed> */
    public static function payload(string $wamid): array
    {
        return [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $wamid,
            'typing_indicator' => ['type' => 'text'],
        ];
    }
}
