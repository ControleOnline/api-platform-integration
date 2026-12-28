<?php

declare(strict_types=1);

namespace ControleOnline\Listener;

use ControleOnline\Service\OAuthRedirectBase;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Auth host relay. The OAuth providers return to https://auth.controleonline.com/oauth/<provider>/return,
 * but the tenant database (and the signed state's secret) live behind the API. When OAUTH_FORWARD_BASE
 * is set (only on the auth host) the whole callback query string is relayed with a 302 to the same
 * path on that base; the API validates the HMAC-signed state, switches to the tenant database in
 * state.app_domain, exchanges the code and stores the token. The auth host never reads the code.
 * The target is a fixed env value, so this is not an open redirect.
 */
class OAuthCallbackForwardSubscriber implements EventSubscriberInterface
{
    public const PATH_PATTERN = '#^/oauth/(shopee|amazon|mercadolivre|linkedin|uber|google)/return$#';

    public static function getSubscribedEvents(): array
    {
        // Before routing/security so no tenant lookup runs on the auth host.
        return [KernelEvents::REQUEST => ['onRequest', 64]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!$request->isMethod('GET') || preg_match(self::PATH_PATTERN, $request->getPathInfo()) !== 1) {
            return;
        }
        $target = $this->targetFor($request->getHost(), $request->getPathInfo(), $request->getQueryString());
        if ($target !== null) {
            $event->setResponse(new RedirectResponse($target, 302));
        }
    }

    public function targetFor(string $requestHost, string $path, ?string $queryString): ?string
    {
        $base = OAuthRedirectBase::env('OAUTH_FORWARD_BASE');
        $parts = $base === '' ? false : parse_url($base);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return null;
        }
        // Never relay to ourselves (loop).
        if (strtolower((string) $parts['host']) === strtolower($requestHost)) {
            return null;
        }

        return rtrim($base, '/') . $path . ($queryString !== null && $queryString !== '' ? '?' . $queryString : '');
    }
}
