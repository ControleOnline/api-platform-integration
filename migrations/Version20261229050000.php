<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Schedules the daily cleanup of the webhook consolidation (api-platform-integration#455). A routine already configured is left as is. */
final class Version20261229050000 extends AbstractMigration
{
    private const KEY = 'webhook_consolidation_cleanup';

    public function getDescription(): string
    {
        return 'Schedule the webhook consolidation cleanup routine';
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
        $key = self::KEY;
        $this->addSql(
            "UPDATE config SET config_value = JSON_SET(config_value, '$.{$key}', JSON_OBJECT('enabled', true, 'cronExpression', '23 3 * * *'))
             WHERE config_key = 'maintenance-routines'
               AND JSON_VALID(config_value)
               AND JSON_EXTRACT(config_value, '$.{$key}') IS NULL"
        );
    }

    public function down(Schema $schema): void
    {
        $key = self::KEY;
        $this->addSql(
            "UPDATE config SET config_value = JSON_REMOVE(config_value, '$.{$key}')
             WHERE config_key = 'maintenance-routines' AND JSON_VALID(config_value)"
        );
    }
}
