<?php

declare(strict_types=1);

namespace ControleOnline\Listener;

use ControleOnline\Service\WebhookInbox\WebhookInboxConfig;
use ControleOnline\Service\WebhookInbox\WebhookReceiver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns the host into the webhook receiver when WEBHOOK_RECEIVER_MODE=1 (only on
 * webhook.controleonline.com, api-platform-integration#486). Runs before routing, security and any
 * tenant/database lookup, so the receiver depends only on Firestore: an API deploy or a database
 * outage no longer stops webhooks from being received. Without the env the API behaves as today.
 */
class WebhookReceiverSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly WebhookReceiver $receiver)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 256]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !WebhookInboxConfig::receiverEnabled()) {
            return;
        }
        $request = $event->getRequest();
        $response = $this->receiver->receive($request) ?? $this->receiver->api($request);
        if ($response !== null) {
            $event->setResponse($response);
        }
    }
}
