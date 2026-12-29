<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/** Helpers over a stored delivery (document written by webhook-receiver/ or a dead payload). */
final class StoredRequest
{
    /** Raw body, decoding base64 when the original was binary (byte for byte: signatures keep matching). */
    public static function body(array $document): string
    {
        $body = (string) ($document['body'] ?? '');
        if (($document['bodyEncoding'] ?? 'raw') === 'base64') {
            $decoded = base64_decode($body, true);

            return $decoded === false ? '' : $decoded;
        }

        return $body;
    }

    /** Fields kept in the central database when an event dies, enough to replay it later. */
    public static function payload(array $event): ?string
    {
        return json_encode([
            'method' => $event['method'] ?? null, 'path' => $event['path'] ?? null, 'query' => $event['query'] ?? null,
            'headers' => $event['headers'] ?? [], 'body' => $event['body'] ?? '', 'bodyEncoding' => $event['bodyEncoding'] ?? 'raw',
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: null;
    }
}
