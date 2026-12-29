<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authentication of the internal batch endpoint: service secret AND source IP (decision of 29/12).
 * WEBHOOK_WORKER_TOKEN (32+ characters) and WEBHOOK_WORKER_ALLOWED_IPS (comma separated, CIDR accepted).
 * With any of them missing the endpoint does not exist (404). The client IP is the one seen by the API
 * (TRUSTED_PROXIES applies, so a forged X-Forwarded-For from outside is ignored).
 */
final class WorkerAuth
{
    public const HEADER = 'X-Webhook-Worker-Token';

    /** @return 200|401|403|404 */
    public static function check(Request $request): int
    {
        $token = WorkerEnv::get('WEBHOOK_WORKER_TOKEN');
        $ips = array_values(array_filter(array_map('trim', explode(',', WorkerEnv::get('WEBHOOK_WORKER_ALLOWED_IPS')))));
        if (strlen($token) < 32 || $ips === []) {
            return 404;
        }
        if (!hash_equals($token, (string) $request->headers->get(self::HEADER, ''))) {
            return 401;
        }

        return IpUtils::checkIp((string) $request->getClientIp(), $ips) ? 200 : 403;
    }
}
