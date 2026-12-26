<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Perfil → Notificações showed the "App e avisos" section in Title Case ("App E Avisos",
 * "Não Instalado"), app-community#2191. /translates/resolve auto-created the default row of the main
 * tenant with MB_CASE_TITLE (fixed in api-platform-common#183), so every pt-BR sentence key of store
 * `notifications` was saved in Title Case with revised = 0.
 *
 * 1. In every tenant, an unrevised pt-BR `notifications` row whose key is a sentence (has a space) and
 *    whose text differs from the key only in letter case gets the key text back (the pt-BR source).
 *    Comparisons are BINARY because the column collation is case-insensitive. Any other text is kept.
 * 2. The revised rows of the main tenant exist for the install/notification journey texts (#2107,
 *    ui-common pwaTexts.js), so the section never depends on an auto-created row again.
 *
 * The live `translate_key` column is varchar(64): a longer text is stored cut and the app's lookup by
 * the full text never matches it, so texts over 64 characters are left out here (follow-up issue).
 */
final class Version20261226070000 extends AbstractMigration
{
    /** pt-BR texts (up to 64 characters) of ui-common src/react/utils/pwaTexts.js, store notifications. */
    private const TEXTS = [
        'Instale o app neste aparelho',
        'Instalar app',
        'Como instalar',
        'Toque em Compartilhar na barra do Safari.',
        'Escolha "Adicionar à Tela de Início".',
        'Toque em "Adicionar".',
        'Para instalar no iPhone, abra esta página no Safari.',
        'Receber avisos neste aparelho?',
        'Avisamos de novos pedidos e mensagens mesmo com o app fechado.',
        'Ativar avisos',
        'Ativando…',
        'Não foi possível ativar os avisos.',
        'Tentar de novo',
        'Agora não',
        'Nova versão disponível',
        'Atualizar',
        'Atualizando…',
        'Sem conexão. Você está vendo a última versão salva.',
        'Conexão de volta.',
        'App e avisos',
        'Instale o app e escolha se este aparelho recebe avisos.',
        'App neste aparelho',
        'Avisos neste aparelho',
        'Instalado',
        'Não instalado',
        'Ativo',
        'Não ativado',
        'Bloqueado no navegador',
        'Sem suporte neste navegador',
        'Precisa instalar o app (iPhone)',
        'Como liberar',
        'Fechar',
    ];

    public function getDescription(): string
    {
        return 'pt-BR notifications texts without Title Case: "App e avisos" section (app-community#2191)';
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

        $this->addSql(
            "UPDATE translate t JOIN language l ON l.id = t.lang_id
             SET t.translate = t.translate_key, t.revised = 1
             WHERE t.store = 'notifications'
               AND t.revised = 0
               AND LOWER(l.language) = 'pt-br'
               AND t.translate_key LIKE '% %'
               AND BINARY LEFT(t.translate_key, 1) = BINARY UPPER(LEFT(t.translate_key, 1))
               AND LOWER(t.translate) = LOWER(t.translate_key)
               AND BINARY t.translate <> BINARY t.translate_key"
        );

        foreach (self::TEXTS as $text) {
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'notifications', 'message', l.id, :text, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE revised = revised",
                ['text' => $text]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
