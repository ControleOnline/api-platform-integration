<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Google\Auth\AccessToken;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Reads a Google-signed identity token (OIDC): the webhook worker on Cloud Run gets one from its own
 * service account, without any key file. Signature, expiry, issuer and audience are checked here.
 */
final class WorkerIdentity
{
    public function __construct(private readonly ?CacheItemPoolInterface $cache = null)
    {
    }

    /** @return string|null e-mail of the service account, null when the token is not valid for $audience */
    public function email(string $token, string $audience): ?string
    {
        if ($token === '' || $audience === '') {
            return null;
        }
        try {
            $claims = (new AccessToken(null, $this->cache))->verify($token, [
                'audience' => $audience,
                'issuer' => AccessToken::OAUTH2_ISSUER_HTTPS,
            ]);
        } catch (\Throwable) {
            return null;
        }

        return is_array($claims) && ($claims['email_verified'] ?? false) === true ? (string) ($claims['email'] ?? '') : null;
    }
}
