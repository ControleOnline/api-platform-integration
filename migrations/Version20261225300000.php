<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts asked by the Design/UX review of ui-ppc#116: the sidebar items "My Companies" / "Tenancies"
 * (store `menu`, type `menu`) and the empty state of the labels modal (store `display`). A text already
 * revised by someone is kept. Menu rows auto-created with the English key in other tenants are fixed too,
 * but only while they are still unrevised.
 */
final class Version20261225300000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['menu', 'menu', 'my_companies', 'Minhas empresas'],
        ['menu', 'menu', 'tenancies', 'Inquilinos'],
        ['display', 'message', 'allLabelsPrintedToday', 'Todas as etiquetas de hoje já foram impressas.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR menu items and labels modal empty state (ui-ppc#116 Design/UX review)';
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

        foreach (self::TEXTS as [$store, $type, $key, $text]) {
            $params = ['store' => $store, 'type' => $type, 'tkey' => $key, 'text' => $text];
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, :store, :type, l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            // Other tenants: only rows still holding the auto-created (unrevised) text.
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = :store AND t.type = :type AND t.translate_key = :tkey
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
