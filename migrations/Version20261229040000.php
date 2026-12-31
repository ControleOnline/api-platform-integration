<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the order history purchase tab, second batch (ui-orders#98 QA rejection): the add button, search
 * placeholder and compact column labels go through `orders/label`, and DefaultTable's period chip reads
 * `configs/label/period_*` (ui-default#103) instead of showing the raw shortcut ("90d").
 *
 * Same rules as Version20261229010000: main tenant row inserted as revised (a revised row is kept); unrevised pt-BR
 * rows of other tenants get the pt-BR text. Keys stay <= 64 chars, texts <= 255.
 */
final class Version20261229040000 extends AbstractMigration
{
    /** [store, type, key, pt-BR text]. */
    private const ROWS = [
        ['orders', 'label', 'newPurchase', 'Nova compra'],
        ['orders', 'label', 'newOrder', 'Novo pedido'],
        ['orders', 'label', 'searchPurchasesPlaceholder', 'ID ou fornecedor'],
        ['orders', 'label', 'searchOrdersPlaceholder', 'Buscar por ID ou cliente'],
        ['orders', 'label', 'purchaseDate', 'Data'],
        ['orders', 'label', 'last12Months', 'Últimos 12 meses'],
        ['configs', 'label', 'period_all', 'Todos'],
        ['configs', 'label', 'period_today', 'Hoje'],
        ['configs', 'label', 'period_yesterday', 'Ontem'],
        ['configs', 'label', 'period_7d', 'Últimos 7 dias'],
        ['configs', 'label', 'period_30d', 'Últimos 30 dias'],
        ['configs', 'label', 'period_90d', 'Últimos 90 dias'],
        ['configs', 'label', 'period_this_month', 'Este mês'],
        ['configs', 'label', 'period_last_month', 'Mês passado'],
        ['configs', 'label', 'period_custom', 'Personalizado'],
        ['configs', 'label', 'period_since', 'Desde'],
        ['configs', 'label', 'period_until', 'Até'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the purchase tab buttons and the DefaultTable period chip (ui-orders#98, ui-default#103)';
    }

    public function up(Schema $schema): void
    {
        $ready = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('translate', 'language', 'people')"
        );
        if ($ready !== 3) {
            $this->addSql('SELECT 1');
            return;
        }

        foreach (self::ROWS as [$store, $type, $key, $text]) {
            $params = ['store' => $store, 'type' => $type, 'key' => $key, 'text' => $text];
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, :store, :type, l.id, :key, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = :store AND t.type = :type AND t.translate_key = :key
                   AND t.revised = 0 AND LOWER(l.language) = 'pt-br'",
                $params
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
