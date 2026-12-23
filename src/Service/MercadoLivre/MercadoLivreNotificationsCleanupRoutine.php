<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MaintenanceRoutineInterface;

/**
 * Daily cleanup of the Mercado Livre notifications in the integration queue (api-platform-integration#436): processed events that need
 * nobody are deleted after 3 days (the duplicate check looks 72 h back and missed_feeds keeps 2 days); events that asked for attention,
 * failed or never ran stay 30 days.
 */
class MercadoLivreNotificationsCleanupRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'mercadolivre_notifications_cleanup';

    public function __construct(private readonly MercadoLivreNotificationsApi $notifications) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Limpeza das notificações do Mercado Livre';
    }

    public function description(): string
    {
        return 'Apaga da fila de integração as notificações já processadas há mais de 3 dias e as que pediram atenção ou falharam há mais de 30 dias.';
    }

    public function run(): array
    {
        return $this->notifications->cleanup();
    }
}
