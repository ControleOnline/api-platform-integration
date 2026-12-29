<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookInbox;

use ControleOnline\Service\WebhookInbox\WebhookEvent;
use ControleOnline\Service\WebhookInbox\WebhookInboxException;
use ControleOnline\Service\WebhookInbox\WebhookInboxStore;

final class InMemoryWebhookInbox implements WebhookInboxStore
{
    /** @var array<string, array<string, array<string, mixed>>> */
    public array $documents = [];
    public bool $down = false;

    public function store(WebhookEvent $event): string
    {
        if ($this->down) {
            throw new WebhookInboxException('down');
        }
        $id = $event->key();
        $this->documents[$event->integration][$id] ??= ['id' => $id] + $event->toDocument();

        return $id;
    }

    public function pending(string $integration, int $limit): array
    {
        $pending = array_filter($this->documents[$integration] ?? [], static fn (array $d): bool => $d['status'] === WebhookEvent::STATUS_PENDING);

        return array_slice(array_values(array_map(static function (array $d): array {
            $d['receivedAt'] = $d['receivedAt']->format(DATE_ATOM);

            return $d;
        }, $pending)), 0, $limit);
    }

    public function consolidate(string $integration, string $id, \DateTimeImmutable $expireAt): bool
    {
        if (!isset($this->documents[$integration][$id])) {
            return false;
        }
        $this->documents[$integration][$id]['status'] = WebhookEvent::STATUS_CONSOLIDATED;
        $this->documents[$integration][$id]['expireAt'] = $expireAt;

        return true;
    }

    public function recordFailure(string $integration, string $id, int $status, string $error, int $maxAttempts): bool
    {
        if (!isset($this->documents[$integration][$id])) {
            return false;
        }
        $attempts = $this->documents[$integration][$id]['attempts'] + (WebhookEvent::isTransientStatus($status) ? 0 : 1);
        $this->documents[$integration][$id]['attempts'] = $attempts;
        $this->documents[$integration][$id]['lastStatus'] = $status;
        $this->documents[$integration][$id]['status'] = $attempts >= $maxAttempts ? WebhookEvent::STATUS_DEAD : WebhookEvent::STATUS_PENDING;

        return true;
    }

    public function purgeExpired(string $integration, \DateTimeImmutable $now, int $limit): int
    {
        $deleted = 0;
        foreach ($this->documents[$integration] ?? [] as $id => $d) {
            if (isset($d['expireAt']) && $d['expireAt'] < $now) {
                unset($this->documents[$integration][$id]);
                ++$deleted;
            }
        }

        return $deleted;
    }
}
