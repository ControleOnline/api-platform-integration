<?php

namespace ControleOnline\Service;

/**
 * Pure parser for Meta WhatsApp Cloud API webhook payloads.
 *
 * messages(): inbound customer messages; statuses(): delivery ticks of the messages we sent
 * (sent / delivered / read / failed, app-community#1783).
 * Non-text messages become a readable placeholder so the conversation keeps context.
 */
final class WhatsAppCloudPayloadParser
{
    /**
     * @param array<string, mixed> $payload
     * @return list<array{wamid: string, phone_number_id: string, display_phone: string, from: string, name: string, type: string, text: string, caption: string, media: ?array{id: string, mime: string, filename: string}, timestamp: int}>
     */
    public static function messages(array $payload): array
    {
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            return [];
        }

        $out = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? '') !== 'messages') {
                    continue;
                }
                $value = (array) ($change['value'] ?? []);
                $metadata = (array) ($value['metadata'] ?? []);
                $names = self::contactNames((array) ($value['contacts'] ?? []));

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $from = preg_replace('/\D/', '', (string) ($message['from'] ?? ''));
                    $wamid = (string) ($message['id'] ?? '');
                    if ($from === '' || $wamid === '') {
                        continue;
                    }
                    $type = (string) ($message['type'] ?? 'text');
                    $out[] = [
                        'wamid' => $wamid,
                        'phone_number_id' => (string) ($metadata['phone_number_id'] ?? ''),
                        'display_phone' => preg_replace('/\D/', '', (string) ($metadata['display_phone_number'] ?? '')),
                        'from' => $from,
                        'name' => $names[$from] ?? '',
                        'type' => $type,
                        'text' => self::text($message, $type),
                        'caption' => trim((string) ($message[$type]['caption'] ?? '')),
                        'media' => self::media($message, $type),
                        'timestamp' => (int) ($message['timestamp'] ?? time()),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Delivery statuses of the messages we sent (app-community#1783).
     *
     * @param array<string, mixed> $payload
     * @return list<array{id: string, status: string}>
     */
    public static function statuses(array $payload): array
    {
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            return [];
        }
        $out = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? '') !== 'messages') {
                    continue;
                }
                foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                    $id = (string) ($status['id'] ?? '');
                    $state = strtolower((string) ($status['status'] ?? ''));
                    if ($id !== '' && $state !== '') {
                        $out[] = ['id' => $id, 'status' => $state];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Meta signs the raw body with the app secret: "sha256=" . hex(hmac).
     */
    public static function isValidSignature(string $rawBody, ?string $header, string $appSecret): bool
    {
        if ($appSecret === '' || !$header || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        return hash_equals($expected, trim($header));
    }

    /** Media types downloaded and stored as the interaction file. */
    public const MEDIA_TYPES = ['image', 'audio', 'video', 'document', 'sticker'];

    /** @return ?array{id: string, mime: string, filename: string} */
    private static function media(array $message, string $type): ?array
    {
        if (!in_array($type, self::MEDIA_TYPES, true) || empty($message[$type]['id'])) {
            return null;
        }

        return [
            'id' => (string) $message[$type]['id'],
            'mime' => (string) ($message[$type]['mime_type'] ?? ''),
            'filename' => (string) ($message[$type]['filename'] ?? ''),
        ];
    }

    /** @return array<string, string> */
    private static function contactNames(array $contacts): array
    {
        $names = [];
        foreach ($contacts as $contact) {
            $waId = preg_replace('/\D/', '', (string) ($contact['wa_id'] ?? ''));
            if ($waId !== '') {
                $names[$waId] = trim((string) ($contact['profile']['name'] ?? ''));
            }
        }

        return $names;
    }

    private static function text(array $message, string $type): string
    {
        return match ($type) {
            'text' => trim((string) ($message['text']['body'] ?? '')),
            'button' => trim((string) ($message['button']['text'] ?? '')),
            'interactive' => trim((string) (
                $message['interactive']['button_reply']['title']
                ?? $message['interactive']['list_reply']['title']
                ?? ''
            )),
            'image', 'video', 'document' => trim('[' . $type . '] ' . (string) ($message[$type]['caption'] ?? '')),
            'location' => sprintf(
                '[location] %s,%s',
                $message['location']['latitude'] ?? '',
                $message['location']['longitude'] ?? ''
            ),
            // Meta explains what it could not deliver (e.g. 131051 "Message type unknown"): keep it so
            // the analyst sees why the text is missing instead of a bare "[unsupported]".
            'unsupported' => trim('[unsupported] ' . self::errorDetails($message)),
            default => '[' . $type . ']',
        };
    }

    private static function errorDetails(array $message): string
    {
        $parts = [];
        foreach ((array) ($message['errors'] ?? []) as $error) {
            $detail = trim((string) ($error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? ''));
            $parts[] = trim(($error['code'] ?? '') . ' ' . $detail);
        }
        $inner = trim((string) ($message['unsupported']['type'] ?? ''));
        if ($inner !== '') {
            $parts[] = 'type=' . $inner;
        }

        return implode('; ', array_filter($parts));
    }
}
