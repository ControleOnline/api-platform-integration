<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookInbox;

use Symfony\Component\HttpFoundation\Request;

/**
 * One delivery as received, byte for byte (api-platform-integration#486).
 *
 * The receiver does not parse nor validate the payload: it keeps the raw body and the provider
 * headers (signatures included) so the replay to the API reaches the current handler exactly as
 * the provider sent it, and that handler keeps validating the signature (iFood, Uber, WhatsApp,
 * Asaas...). Nothing is weakened: an event with a forged signature is stored, then rejected by the
 * handler on replay and never consolidated.
 */
final class WebhookEvent
{
    /** Hop-by-hop / proxy headers that must not be replayed nor stored. */
    private const DROP_HEADERS = [
        'host', 'cookie', 'content-length', 'connection', 'keep-alive', 'transfer-encoding',
        'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-forwarded-port', 'x-forwarded-prefix',
        'x-real-ip', 'forwarded', 'cdn-loop', 'x-php-ob-level',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_CONSOLIDATED = 'consolidated';
    public const STATUS_DEAD = 'dead';

    /**
     * Replay outcomes that say "the API is not there", not "the handler refused this event":
     * 0 = unreachable (connect/timeout), 429 = throttled, 502/503/504 = proxy/API unavailable.
     * They never count as an attempt, so an outage of any length cannot turn events 'dead' (QA #486).
     */
    public const TRANSIENT_STATUSES = [0, 429, 502, 503, 504];

    public static function isTransientStatus(int $status): bool
    {
        return in_array($status, self::TRANSIENT_STATUSES, true);
    }

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $integration,
        public readonly string $method,
        public readonly string $path,
        public readonly string $query,
        public readonly array $headers,
        public readonly string $body,
        public readonly int $receivedAt,
    ) {
    }

    public static function fromRequest(string $integration, Request $request, ?int $now = null): self
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $name = strtolower((string) $name);
            if (in_array($name, self::DROP_HEADERS, true) || str_starts_with($name, 'cf-')) {
                continue;
            }
            $headers[$name] = implode(', ', array_map('strval', (array) $values));
        }
        ksort($headers);

        return new self(
            $integration,
            strtoupper($request->getMethod()),
            $request->getPathInfo(),
            (string) $request->getQueryString(),
            $headers,
            $request->getContent(),
            $now ?? time(),
        );
    }

    /**
     * Document id: identical redeliveries (provider retry of the same event) collapse into one
     * document, so a retry after a timeout never creates a second event.
     */
    public function key(): string
    {
        return hash('sha256', implode("\n", [$this->integration, $this->method, $this->path, $this->query, $this->body]));
    }

    /** @return array<string, mixed> plain document stored in the integration collection */
    public function toDocument(): array
    {
        $binary = !mb_check_encoding($this->body, 'UTF-8');

        return [
            'integration' => $this->integration,
            'method' => $this->method,
            'path' => $this->path,
            'query' => $this->query,
            'headers' => $this->headers,
            'body' => $binary ? base64_encode($this->body) : $this->body,
            'bodyEncoding' => $binary ? 'base64' : 'raw',
            'status' => self::STATUS_PENDING,
            'attempts' => 0,
            'receivedAt' => new \DateTimeImmutable('@' . $this->receivedAt),
        ];
    }

    /** Raw body of a stored document, decoding base64 when the original was binary. */
    public static function bodyOf(array $document): string
    {
        $body = (string) ($document['body'] ?? '');
        if (($document['bodyEncoding'] ?? 'raw') === 'base64') {
            $decoded = base64_decode($body, true);

            return $decoded === false ? '' : $decoded;
        }

        return $body;
    }
}
