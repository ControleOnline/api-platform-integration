<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the fixed printer of the device (ui-common#289, integration#520): field
 * "Impressora fixa deste aparelho", its states and the line that says what the DISPLAY print button
 * does. A text already revised by someone is kept.
 */
final class Version20261225800000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['configs', 'title', 'displayAndPrinter', 'Display vinculado e impressora'],
        ['configs', 'label', 'fixedPrinter', 'Impressora fixa deste aparelho'],
        ['configs', 'label', 'noFixedPrinter', 'Nenhuma (sem impressora fixa)'],
        ['configs', 'label', 'printersOfDevice', 'Ligadas a este aparelho'],
        ['configs', 'label', 'otherCompanyPrinters', 'Outras impressoras da empresa'],
        ['configs', 'label', 'printerUnavailable', 'indisponível'],
        ['configs', 'label', 'loadingPrinters', 'Carregando impressoras…'],
        ['configs', 'label', 'saving', 'Salvando…'],
        ['configs', 'label', 'retry', 'Tentar de novo'],
        ['configs', 'message', 'fixedPrinterHelp', 'A impressora fixa é usada pelo botão Imprimir do display. Com "Pode trocar de impressora?" em Não, ele imprime nela sem perguntar; em Sim, abre a escolha com ela marcada.'],
        ['configs', 'message', 'printButtonFixed', 'O botão Imprimir usa sempre {printer}, sem perguntar.'],
        ['configs', 'message', 'printButtonChoice', 'O botão Imprimir abre a escolha de impressora, com {printer} marcada.'],
        ['configs', 'message', 'printButtonChoiceNoFixed', 'O botão Imprimir abre a escolha de impressora.'],
        ['configs', 'message', 'printButtonNoFixed', 'Sem impressora fixa, o display imprime na impressora padrão da empresa. Escolha uma para este aparelho.'],
        ['configs', 'message', 'fixedPrinterUnavailable', 'A impressora fixa ({printer}) não está mais cadastrada na empresa. Escolha outra ou "Nenhuma".'],
        ['configs', 'message', 'fixedPrinterSaved', 'Impressora fixa salva.'],
        ['configs', 'message', 'fixedPrinterSaveError', 'Não foi possível salvar a impressora fixa. A escolha anterior foi mantida.'],
        ['configs', 'message', 'noCompanyPrinters', 'Nenhuma impressora cadastrada na empresa. Cadastre uma impressora em Aparelhos para escolher aqui.'],
        ['configs', 'message', 'autoPrintNeedsPrinter', 'A impressão automática precisa de uma impressora fixa. Desligue "Imprimir produtos automaticamente" antes de tirar a impressora.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the fixed printer of the device (ui-common#289)';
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
