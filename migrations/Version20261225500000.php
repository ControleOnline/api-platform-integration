<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the stock location form (ui-products#78, integration#514): labels, placeholder, accessibility
 * labels, validation and save-error messages, and the "Salvando…" footer button. Store `products`, type `stock`.
 * A text already revised by someone is kept.
 */
final class Version20261225500000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['products', 'stock', 'locationName', 'Nome do local'],
        ['products', 'stock', 'locationNamePlaceholder', 'Ex: Estoque Principal, Despensa...'],
        ['products', 'stock', 'locationType', 'Tipo'],
        ['products', 'stock', 'locationTypeHelpButton', 'O que significa cada tipo'],
        ['products', 'stock', 'locationNameRequired', 'Informe o nome do local.'],
        ['products', 'stock', 'locationTypeRequired', 'Escolha o tipo do local.'],
        ['products', 'stock', 'locationSaveError', 'Não foi possível salvar o local.'],
        ['products', 'stock', 'locationSaveErrorHint', 'Confira a conexão e tente de novo.'],
        ['products', 'stock', 'saving', 'Salvando…'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the stock location form (ui-products#78)';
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
