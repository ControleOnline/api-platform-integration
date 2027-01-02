<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the status page visibility card in the C3PO service detail (app-monitor#29,
 * api-platform-integration#790). A text already revised by someone is kept.
 */
final class Version20270102130000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['monitor', 'title', 'status_page', 'Página de status'],
        ['monitor', 'button', 'make_public', 'Tornar público'],
        ['monitor', 'button', 'make_internal', 'Tornar interno'],
        ['monitor', 'message', 'service_public_help', 'Público: aparece na página de status do site.'],
        ['monitor', 'message', 'service_internal_help', 'Interno: não aparece na página de status do site.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the C3PO status page visibility card';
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
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, :store, :type, l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                ['store' => $store, 'type' => $type, 'tkey' => $key, 'text' => $text]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
