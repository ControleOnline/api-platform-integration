<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use ControleOnline\Service\MaintenanceRoutineInterface;
use ControleOnline\Service\WebhookInbox\WebhookInboxConfig;

/**
 * Admin maintenance cron (app:maintenance:run): deletes the webhook consolidation of the central
 * database. Processed events are kept WEBHOOK_CONSOLIDATION_DAYS (default 7); dead ones (payload kept
 * for inspection/reprocess) WEBHOOK_CONSOLIDATION_DEAD_DAYS (default 90).
 */
class WebhookConsolidationCleanupRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'webhook_consolidation_cleanup';

    public function __construct(private readonly ConsolidationStore $consolidation)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Limpeza da consolidação dos webhooks';
    }

    public function description(): string
    {
        return 'Apaga do banco central o registro dos webhooks já processados (padrão 7 dias) e os que morreram (padrão 90 dias).';
    }

    public function run(): array
    {
        $now = new \DateTimeImmutable();
        $done = max(1, (int) (WebhookInboxConfig::env('WEBHOOK_CONSOLIDATION_DAYS') ?: 7));
        $dead = max(1, (int) (WebhookInboxConfig::env('WEBHOOK_CONSOLIDATION_DEAD_DAYS') ?: 90));

        try {
            return ['deleted' => $this->consolidation->purge($now->modify("-$done days"), $now->modify("-$dead days"), 5000)];
        } catch (\Throwable $exception) {
            return ['error' => $exception->getMessage()];
        }
    }
}
