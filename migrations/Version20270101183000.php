<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the print server screen (ui-common PrintServerPage / PRINT_SERVER_TEXTS,
 * ui-common#402 Design/UX review): store `configs`, type `print_server`. Customer wording with
 * accents and without the Firebase/WebSocket channel. New keys on purpose: the rows of
 * Version20270101170000 carry the old wording and are no longer read by the app.
 *
 * Same rules as Version20270101170000: main tenant row inserted as revised (a revised row is kept);
 * unrevised pt-BR rows of other tenants get the pt-BR text. Keys stay <= 64 chars, texts <= 255.
 */
final class Version20270101183000 extends AbstractMigration
{
    /** [store, type, key, pt-BR text]. */
    private const ROWS = [
        ['configs', 'print_server', 'title', 'Servidor de impressão'],
        ['configs', 'print_server', 'realtimeConnected', 'Conectado: recebendo trabalhos em tempo real.'],
        ['configs', 'print_server', 'realtimeDisconnected', 'Sem conexão em tempo real. A fila de impressão é conferida a cada 5 minutos.'],
        ['configs', 'print_server', 'noThermalModule', 'Este aparelho não tem o módulo de impressão Bluetooth/USB. Use o app Android.'],
        ['configs', 'print_server', 'noPrinters', 'Nenhuma impressora Bluetooth/USB cadastrada com este aparelho como responsável.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR customer texts of the print server screen configs/print_server (ui-common#402)';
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
