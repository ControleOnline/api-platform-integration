<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts added by the QA fix of app-community#2141:
 * - store `assistant` (ui-ppc assistantTexts.js): mín./máx. of the "?" explanation and the AI letter
 *   when it has no name;
 * - store `configs` (ui-crm aiPhotoTexts.js): "Foto da IA" in the service settings (ui-crm#154).
 * /translates/resolve auto-creates missing keys as Title Case English (revised = 0), which the app would show.
 *
 * Same rules as Version20261227100000: main tenant row inserted as revised (a revised row is kept);
 * unrevised pt-BR rows of other tenants get the pt-BR text.
 */
final class Version20261227110000 extends AbstractMigration
{
    /** [store, type, key, pt-BR text]. */
    private const ROWS = [
        ['assistant', 'label', 'minimumShort', 'mín.'],
        ['assistant', 'label', 'maximumShort', 'máx.'],
        ['assistant', 'label', 'aiFallback', 'IA'],
        ['configs', 'title', 'aiPhoto', 'Foto da IA'],
        ['configs', 'label', 'aiPhotoNoun', 'foto da IA'],
        ['configs', 'label', 'aiPhotoFileType', 'imagem'],
        ['configs', 'label', 'aiPhotoSearch', 'Buscar imagem'],
        ['configs', 'label', 'aiPhotoNoneLinked', 'Nenhuma foto vinculada.'],
        ['configs', 'label', 'aiPhotoNoImages', 'Nenhuma imagem encontrada.'],
        ['configs', 'label', 'aiFallback', 'IA'],
        ['configs', 'button', 'aiPhotoSend', 'Enviar foto'],
        ['configs', 'button', 'aiPhotoChange', 'Trocar foto'],
        ['configs', 'button', 'aiPhotoSendLong', 'Enviar foto da IA'],
        ['configs', 'button', 'aiPhotoUploadNew', 'Enviar nova'],
        ['configs', 'message', 'aiPhotoSaveNameFirst', 'Salve o nome da IA para poder enviar a foto.'],
        ['configs', 'message', 'aiPhotoInvalidType', 'Escolha uma imagem (PNG, JPG ou WEBP).'],
        ['configs', 'message', 'aiPhotoUploadError', 'Não foi possível enviar a foto da IA.'],
        ['configs', 'message', 'aiPhotoAttachError', 'Não foi possível vincular a foto da IA.'],
        ['configs', 'message', 'aiPhotoUpdated', 'Foto da IA atualizada.'],
        ['configs', 'message', 'aiPhotoLinked', 'Foto da IA vinculada.'],
        ['configs', 'message', 'aiPhotoRemoved', 'Foto da IA removida.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the product assistant QA fix and of Foto da IA (app-community#2141)';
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
