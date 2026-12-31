<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authentication of the internal batch endpoint: service secret AND the origin of the call. The origin is
 * proved by the Google identity of the worker (Cloud Run has no fixed IP), by the source IP, or by both:
 *
 *   WEBHOOK_WORKER_TOKEN             secret, 32+ characters (header X-Webhook-Worker-Token)
 *   WEBHOOK_WORKER_SERVICE_ACCOUNT   e-mail of the worker's service account (header X-Webhook-Worker-Identity,
 *   WEBHOOK_WORKER_AUDIENCE          Google-signed token issued for this audience; both are required together)
 *   WEBHOOK_WORKER_ALLOWED_IPS       comma separated, CIDR accepted
 *
 * Every configured proof is required. Without the secret, or without any proof of origin, the endpoint does
 * not exist (404). The client IP is the one seen by the API (TRUSTED_PROXIES applies, so a forged
 * X-Forwarded-For from outside is ignored).
 */
final class WorkerAuth
{
    public const HEADER = 'X-Webhook-Worker-Token';
    public const IDENTITY_HEADER = 'X-Webhook-Worker-Identity';

    /**
     * @param (\Closure(string, string): ?string)|null $identity token, audience => verified e-mail (WorkerIdentity)
     * @return 200|401|403|404
     */
    public static function check(Request $request, ?\Closure $identity = null): int
    {
        $token = WorkerEnv::get('WEBHOOK_WORKER_TOKEN');
        $account = WorkerEnv::get('WEBHOOK_WORKER_SERVICE_ACCOUNT');
        $audience = WorkerEnv::get('WEBHOOK_WORKER_AUDIENCE');
        $ips = array_values(array_filter(array_map('trim', explode(',', WorkerEnv::get('WEBHOOK_WORKER_ALLOWED_IPS')))));
        if (strlen($token) < 32 || ($account === '' && $ips === []) || ($account !== '' && $audience === '')) {
            return 404;
        }
        if (!hash_equals($token, (string) $request->headers->get(self::HEADER, ''))) {
            return 401;
        }
        if ($ips !== [] && !IpUtils::checkIp((string) $request->getClientIp(), $ips)) {
            return 403;
        }
        if ($account !== '') {
            $email = $identity === null ? null : $identity((string) $request->headers->get(self::IDENTITY_HEADER, ''), $audience);
            if ($email === null || !hash_equals(strtolower($account), strtolower($email))) {
                return 403;
            }
        }

        return 200;
    }
}
