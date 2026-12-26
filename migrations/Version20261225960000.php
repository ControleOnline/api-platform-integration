<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR "Início" / "Perfil" for the bottom bar asked by the Design/UX review of ui-ppc#116: the device
 * detail on phones showed "Home" / "Profile". The toolbar reads store `menu`, type `menu`; the preset
 * fallbacks read other stores with the same keys. Only rows whose pt-BR text is exactly the English word
 * are changed (in every tenant, revised or not, because "Home" is never a pt-BR text); any other text a
 * person wrote is kept.
 */
final class Version20261225960000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string}> key, English text, pt-BR text */
    private const TEXTS = [
        ['home', 'Home', 'Início'],
        ['profile', 'Profile', 'Perfil'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR bottom bar Início/Perfil instead of Home/Profile (ui-ppc#116 Design/UX review)';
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

        foreach (self::TEXTS as [$key, $english, $text]) {
            $params = ['tkey' => $key, 'english' => $english, 'text' => $text];
            // The toolbar row of the main tenant must exist even where it was never auto-created.
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'menu', 'menu', l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE
                   revised = IF(translate = :english, 1, revised),
                   translate = IF(translate = :english, VALUES(translate), translate)",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.translate_key = :tkey AND t.translate = :english AND LOWER(l.language) = 'pt-br'",
                $params
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
