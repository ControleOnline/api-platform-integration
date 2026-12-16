<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The shipping conference display shows label printing only with the device option
 * display-label-print-enabled (off by default, ui-ppc#39). Devices that already use the Mercado Livre
 * conference keep printing: MANAGER devices and DISPLAY devices linked to a display, in companies with
 * Mercado Livre connected, get the option on. The rows are copied to a backup table first (#284).
 */
final class Version20261216150000 extends AbstractMigration
{
    private const BACKUP_TABLE = 'device_configs_backup_20261216';

    private const TARGET = "
        dc.device_type IN ('MANAGER', 'DISPLAY')
        AND JSON_VALID(dc.configs)
        AND CHAR_LENGTH(dc.configs) < 980
        AND (dc.device_type = 'MANAGER' OR JSON_EXTRACT(dc.configs, '$.\"display-id\"') IS NOT NULL)
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(dc.configs, '$.\"display-label-print-enabled\"')), '') <> '1'
        AND EXISTS (
            SELECT 1 FROM config c
            WHERE c.people_id = dc.people_id
              AND c.config_key = 'mercado-livre-user-id'
              AND TRIM(COALESCE(c.config_value, '')) <> ''
        )
    ";

    public function getDescription(): string
    {
        return 'Keep label printing on the devices that already use the Mercado Livre conference display';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tablesExist()) {
            $this->addSql('SELECT 1');
            return;
        }

        $this->addSql('CREATE TABLE IF NOT EXISTS ' . self::BACKUP_TABLE . ' AS SELECT dc.* FROM device_configs dc WHERE ' . self::TARGET);
        $this->addSql(
            "UPDATE device_configs dc SET dc.configs = JSON_SET(dc.configs, '$.\"display-label-print-enabled\"', '1') WHERE "
            . self::TARGET
        );
    }

    public function down(Schema $schema): void
    {
        $hasBackup = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::BACKUP_TABLE . "'"
        );
        if (!$hasBackup) {
            $this->addSql('SELECT 1');
            return;
        }

        $this->addSql('UPDATE device_configs dc JOIN ' . self::BACKUP_TABLE . ' b ON b.id = dc.id SET dc.configs = b.configs');
        $this->addSql('DROP TABLE ' . self::BACKUP_TABLE);
    }

    private function tablesExist(): bool
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('device_configs', 'config')"
        ) === 2;
    }
}
