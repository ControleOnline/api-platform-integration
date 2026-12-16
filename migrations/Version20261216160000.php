<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Schedules the Mercado Livre label cache routines in the "maintenance-routines" config of the main company
 * (every 15 minutes the cache job, daily the safety cleanup). A routine already configured is left as is.
 */
final class Version20261216160000 extends AbstractMigration
{
    private const ROUTINES = [
        'mercadolivre_label_cache' => '*/15 * * * *',
        'mercadolivre_label_cache_cleanup' => '35 3 * * *',
    ];

    public function getDescription(): string
    {
        return 'Schedule the Mercado Livre label cache routines';
    }

    public function up(Schema $schema): void
    {
        $hasConfig = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'config'"
        );
        if (!$hasConfig) {
            $this->addSql('SELECT 1');
            return;
        }

        foreach (self::ROUTINES as $key => $cron) {
            $this->addSql(
                "UPDATE config SET config_value = JSON_SET(config_value, '$.{$key}', JSON_OBJECT('enabled', true, 'cronExpression', '{$cron}'))
                 WHERE config_key = 'maintenance-routines'
                   AND JSON_VALID(config_value)
                   AND JSON_EXTRACT(config_value, '$.{$key}') IS NULL"
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::ROUTINES) as $key) {
            $this->addSql(
                "UPDATE config SET config_value = JSON_REMOVE(config_value, '$.{$key}')
                 WHERE config_key = 'maintenance-routines' AND JSON_VALID(config_value)"
            );
        }
    }
}
