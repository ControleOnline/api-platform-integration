<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the empty-address error of a Bluetooth/USB printer (ui-common printer form, QA review of
 * ui-ppc#116): store `configs`, type `message`. A text already revised by someone is kept.
 */
final class Version20261225970000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string}> key, text */
    private const TEXTS = [
        ['printerBluetoothAddressMissing', 'Selecione ou informe o endereço Bluetooth (MAC) da impressora.'],
        ['printerUsbAddressMissing', 'Selecione ou informe o endereço USB (vendorId:productId) da impressora.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR Bluetooth/USB empty-address errors of the printer form (ui-ppc#116 QA review)';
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

        foreach (self::TEXTS as [$key, $text]) {
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'configs', 'message', l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                ['tkey' => $key, 'text' => $text]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
