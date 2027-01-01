<?php

declare(strict_types=1);

namespace WebhookReceiver;

/**
 * Minimal receiver of webhook.controleonline.com (api-platform-integration#455).
 *
 * Plain PHP 8.1+, no framework, no Composer, no database: it only stores the raw delivery in Firestore
 * (webhooks/{provider}/events/{id}) and answers 2xx at once. All business logic runs in the API,
 * fed by the worker (webhook-worker/). Signature is checked here only for providers whose secret is global
 * (env WEBHOOK_SECRET_*, see SIGNATURES); per-tenant secrets (Asaas token, iFood/Uber keys kept in the tenant
 * database) are checked by the real handler when the worker processes the event. GitHub and Clicksign have no
 * per-tenant secret, so without their WEBHOOK_SECRET_* their deliveries are refused here (SECRET_REQUIRED).
 *
 * iFood KEEPALIVE is the only delivery answered with content: iFood keeps online the stores listed in the
 * answer (see ifoodKeepalive).
 */
final class Receiver
{
    /** regex => provider */
    public const ROUTES = [
        '#^/webhook/ifood$#' => 'ifood',
        '#^/webhook/99food$#' => 'food99',
        '#^/webhook/uber$#' => 'uber',
        '#^/webhook/whatsapp$#' => 'whatsapp',
        '#^/webhook/whatsapp-cloud$#' => 'whatsapp_cloud',
        '#^/(webhook/github|github/webhook|oauth/github/notifications)$#' => 'github',
        '#^/webhook/asaas/return/[^/]+$#' => 'asaas',
        '#^/webhook/clicksign$#' => 'clicksign',
        '#^/webhook/transcription$#' => 'transcription',
        '#^/oauth/mercadolivre/notifications$#' => 'mercadolivre',
        '#^/[^/]+/oauth/mercadolivre/notifications$#' => 'mercadolivre',
    ];

    /** Providers whose current handler answers 202 (the receiver keeps the same status). */
    private const ACCEPTED_202 = ['ifood', 'asaas'];

    /** Headers never stored (proxy/hop-by-hop; cookies and cf-* are noise or personal). */
    private const DROP_HEADERS = ['host', 'cookie', 'content-length', 'connection', 'keep-alive', 'transfer-encoding',
        'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-forwarded-port', 'x-real-ip', 'forwarded', 'cdn-loop'];

    /**
     * Provider => [header, scheme, secret env] for HMAC-SHA256 of the raw body with a global secret.
     * scheme: "hex" (header = hex), "sha256=" (header = sha256=hex).
     * /webhook/whatsapp is NOT here: it is the authenticated gateway route (no Meta signature); only the
     * Meta Cloud API route carries X-Hub-Signature-256.
     */
    public const SIGNATURES = [
        'github' => ['x-hub-signature-256', 'sha256=', 'WEBHOOK_SECRET_GITHUB'],
        'whatsapp_cloud' => ['x-hub-signature-256', 'sha256=', 'WEBHOOK_SECRET_WHATSAPP'],
        'ifood' => ['x-ifood-signature', 'hex', 'WEBHOOK_SECRET_IFOOD'],
        'uber' => ['x-uber-signature', 'hex', 'WEBHOOK_SECRET_UBER'],
        'clicksign' => ['content-hmac', 'sha256=', 'WEBHOOK_SECRET_CLICKSIGN'],
    ];

    /**
     * Providers refused with 503 when their global secret is missing (api-platform-integration#492, #494): that secret
     * is their only proof of origin, so an unchecked delivery would be a forged event stored as a real one.
     */
    private const SECRET_REQUIRED = ['github', 'clicksign'];

    /** One KEEPALIVE per interval still goes to the API: its monitor alerts after 15 minutes without iFood (#390). */
    private const KEEPALIVE_SAMPLE_SECONDS = 300;

    /** @param \Closure(string $provider, string $id, array $document): void $store throws on failure
     *  @param \Closure(string $name): string $env
     *  @param (\Closure(string $key): bool)|null $firstTime true once per key; spares a Firestore write per KEEPALIVE */
    public function __construct(
        private readonly \Closure $store,
        private readonly \Closure $env,
        private readonly ?\Closure $spool = null,
        private readonly ?\Closure $firstTime = null,
    )
    {
    }

    public static function provider(string $method, string $path): ?string
    {
        if (strtoupper($method) !== 'POST') {
            return null;
        }
        foreach (self::ROUTES as $pattern => $provider) {
            if (preg_match($pattern, '/' . ltrim($path, '/')) === 1) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>} status, JSON body, extra headers
     */
    public function handle(string $method, string $path, string $query, array $headers, string $body, ?int $now = null): array
    {
        $now ??= time();
        if ($path === '/health') {
            return [200, ['ok' => true], []];
        }
        $verify = $this->whatsAppVerify($method, $path, $query);
        if ($verify !== null) {
            return $verify;
        }
        $provider = self::provider($method, $path);
        if ($provider === null) {
            return [404, ['error' => 'unknown webhook'], []];
        }
        if (strlen($body) > 1_000_000) {
            return [413, ['error' => 'payload too large'], []];
        }

        // api-whisper authenticates with a shared token (same value as the API), not with an HMAC.
        $expectedToken = $provider === 'transcription' ? ($this->env)('WHISPER_CALLBACK_TOKEN') : '';
        if ($expectedToken !== '' && !hash_equals($expectedToken, trim($headers['x-whisper-token'] ?? ''))) {
            return [401, ['error' => 'invalid token'], []];
        }

        $signature = $this->checkSignature($provider, $headers, $body);
        if ($signature === 'unchecked' && in_array($provider, self::SECRET_REQUIRED, true)) {
            // Never a 2xx without proof of origin: the provider redelivers once the secret is configured.
            return [503, ['accepted' => false, 'error' => $provider . ' secret not configured'], ['Retry-After' => '300']];
        }
        $keepalive = $provider === 'ifood' ? $this->ifoodKeepalive($signature, $body) : null;
        if ($keepalive !== null && $keepalive['only'] && $keepalive['status'] === 202) {
            $bucket = 'keepalive-' . intdiv($now, self::KEEPALIVE_SAMPLE_SECONDS);
            if ($this->firstTime === null || ($this->firstTime)($bucket)) {
                try {
                    ($this->store)($provider, hash('sha256', $provider . "\n" . $bucket), self::document($provider, $method, $path, $query, $headers, $body, $signature, $now));
                } catch (\Throwable $exception) {
                    // Only the monitor misses it; the stores must stay online.
                    error_log('[webhook-receiver] ifood keepalive not stored: ' . $exception->getMessage());
                }
            }
        }
        if ($keepalive !== null && ($keepalive['only'] || $keepalive['status'] !== 202)) {
            return [$keepalive['status'], $keepalive['answer'], []];
        }
        // iFood orders: a secret this host does not know must not lose the order. The API knows every secret
        // and decides; a forged one is refused there and never processed.
        if ($signature === 'invalid' && $provider !== 'ifood') {
            return [401, ['error' => 'invalid signature'], []];
        }

        // Identical redelivery (provider retry) collapses into the same document.
        $id = hash('sha256', implode("\n", [$provider, strtoupper($method), $path, $query, $body]));
        $document = self::document($provider, $method, $path, $query, $headers, $body, $signature, $now);

        try {
            ($this->store)($provider, $id, $document);
        } catch (\Throwable $exception) {
            if ($this->spool !== null) {
                try {
                    // Firestore down: keep the event on local disk (drained by bin/drain-spool.php) and still answer 2xx.
                    ($this->spool)($provider, $id, $document);

                    return [in_array($provider, self::ACCEPTED_202, true) ? 202 : 200, self::accepted($provider, $id, $keepalive) + ['spooled' => true], []];
                } catch (\Throwable) {
                }
            }
            error_log('[webhook-receiver] ' . $provider . ' not stored: ' . $exception->getMessage());

            return [503, ['accepted' => false, 'error' => 'temporarily unavailable'], ['Retry-After' => '30']];
        }

        return [in_array($provider, self::ACCEPTED_202, true) ? 202 : 200, self::accepted($provider, $id, $keepalive), []];
    }

    /** Body the provider expects: 99Food reads errno; a mixed iFood delivery still lists the stores online. */
    private static function accepted(string $provider, string $id, ?array $keepalive): array
    {
        return match (true) {
            $keepalive !== null => $keepalive['answer'],
            $provider === 'food99' => ['errno' => 0, 'errmsg' => 'ok', 'id' => $id],
            default => ['accepted' => true, 'id' => $id],
        };
    }

    private static function document(string $provider, string $method, string $path, string $query, array $headers, string $body, string $signature, int $now): array
    {
        $clean = [];
        foreach ($headers as $name => $value) {
            $name = strtolower($name);
            if (!in_array($name, self::DROP_HEADERS, true) && !str_starts_with($name, 'cf-')) {
                $clean[$name] = $value;
            }
        }
        ksort($clean);
        $binary = !mb_check_encoding($body, 'UTF-8');

        return [
            'integration' => $provider,
            'method' => strtoupper($method),
            'path' => $path,
            'query' => $query,
            'headers' => $clean,
            'body' => $binary ? base64_encode($body) : $body,
            'bodyEncoding' => $binary ? 'base64' : 'raw',
            'signature' => $signature,
            'attempts' => 0,
            'receivedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
        ];
    }

    /**
     * Same answer as the API (iFoodController): 202 with the merchantIds received, or the default body when
     * the KEEPALIVE has none. The signature is mandatory here because nobody checks it later for this answer;
     * without WEBHOOK_SECRET_IFOOD it answers 503, never a wrong 2xx that would take the stores offline.
     *
     * @return array{only: bool, status: int, answer: array<string, mixed>}|null null = no KEEPALIVE inside
     */
    private function ifoodKeepalive(string $signature, string $body): ?array
    {
        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            return null;
        }
        $merchants = [];
        $keepalives = 0;
        $events = array_is_list($payload) ? $payload : [$payload];
        foreach ($events as $event) {
            $code = is_array($event) ? ($event['fullCode'] ?? $event['code'] ?? '') : '';
            if (!is_scalar($code) || strtoupper(trim((string) $code)) !== 'KEEPALIVE') {
                continue;
            }
            ++$keepalives;
            foreach (is_array($event['merchantIds'] ?? null) ? $event['merchantIds'] : [] as $merchant) {
                if (is_string($merchant) && $merchant !== '') {
                    $merchants[$merchant] = true;
                }
            }
        }
        if ($keepalives === 0) {
            return null;
        }
        $only = $keepalives === count($events);
        if ($signature === 'unchecked') {
            return ['only' => $only, 'status' => 503, 'answer' => ['accepted' => false, 'error' => 'ifood secret not configured']];
        }
        if ($signature === 'invalid') {
            return ['only' => $only, 'status' => 401, 'answer' => ['error' => 'invalid signature']];
        }

        return [
            'only' => $only,
            'status' => 202,
            'answer' => $merchants !== [] ? ['merchantIds' => array_keys($merchants)] : ['accepted' => true, 'queued' => count($events) - $keepalives],
        ];
    }

    /** @return 'ok'|'unchecked'|'invalid' */
    private function checkSignature(string $provider, array $headers, string $body): string
    {
        if (!isset(self::SIGNATURES[$provider])) {
            return 'unchecked';
        }
        [$header, $scheme, $secretEnv] = self::SIGNATURES[$provider];
        // More than one application (e.g. two iFood apps): comma separated.
        $secrets = array_filter(array_map('trim', explode(',', ($this->env)($secretEnv))));
        if ($secrets === []) {
            return 'unchecked';
        }
        $given = strtolower(trim($headers[$header] ?? ''));
        foreach ($secrets as $secret) {
            if ($given !== '' && hash_equals(($scheme === 'hex' ? '' : $scheme) . hash_hmac('sha256', $body, $secret), $given)) {
                return 'ok';
            }
        }

        return 'invalid';
    }

    /**
     * Meta handshake: GET /webhook/whatsapp(-cloud)?hub.mode=subscribe&hub.verify_token=…&hub.challenge=…
     * (parse_str turns "hub.mode" into "hub_mode").
     */
    private function whatsAppVerify(string $method, string $path, string $query): ?array
    {
        if (strtoupper($method) !== 'GET' || preg_match('#^/webhook/whatsapp(-cloud)?$#', $path) !== 1) {
            return null;
        }
        // Same token the API uses today (WHATSAPP_CLOUD_VERIFY_TOKEN), so the Meta console keeps its value.
        $expected = ($this->env)('WHATSAPP_CLOUD_VERIFY_TOKEN') ?: ($this->env)('WHATSAPP_VERIFY_TOKEN');
        if ($expected === '') {
            return [404, ['error' => 'not configured'], []];
        }
        parse_str($query, $q);
        if (($q['hub_mode'] ?? '') === 'subscribe' && hash_equals($expected, (string) ($q['hub_verify_token'] ?? ''))) {
            return [200, ['__raw' => (string) ($q['hub_challenge'] ?? '')], []];
        }

        return [403, ['error' => 'forbidden'], []];
    }
}
