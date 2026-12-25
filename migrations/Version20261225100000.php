<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the ui-ppc#116 block: picking lookup/search (store `display`, type `picking`), shipment
 * details and labels modal (store `display`), and the device / printer screens of ui-common (store
 * `configs`). A text already revised by someone is kept; the two picking texts whose wording changed are
 * replaced only while they still hold the old default.
 */
final class Version20261225100000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['display', 'picking', 'linkCodeHint', 'O produto escolhido passa a ter o código'],
        ['display', 'picking', 'searchEmpty', 'Nenhum produto da lista com esse SKU ou nome.'],
        ['display', 'picking', 'consultTitle', 'Consulta'],
        ['display', 'picking', 'consultHint', 'nada para separar deste produto agora'],
        ['display', 'picking', 'price', 'Preço'],
        ['display', 'picking', 'stockOwn', 'Estoque'],
        ['display', 'picking', 'stockFull', 'No Full'],
        ['display', 'picking', 'stockByWarehouse', 'Estoque por galpão'],
        ['display', 'picking', 'noStock', 'Sem estoque cadastrado nos galpões.'],
        ['display', 'label', 'detailOrder', 'Pedido'],
        ['display', 'label', 'detailMode', 'Envio'],
        ['display', 'label', 'detailReceiver', 'Para'],
        ['display', 'label', 'detailZip', 'CEP'],
        ['display', 'label', 'printOn', 'Imprimir em'],
        ['display', 'label', 'printerOfDevice', 'Impressora deste aparelho'],
        ['display', 'label', 'browserPrint', 'Navegador (PDF)'],
        ['display', 'label', 'labelFormat', 'Formato'],
        ['display', 'label', 'a4FourPerSheet', 'A4 (4 por folha)'],
        ['display', 'label', 'thermalRoll', 'Térmica contínua'],
        ['display', 'message', 'thermal80Hint', 'A etiqueta vai como imagem ESC/POS de 80 mm (576 pontos), sem margem em branco.'],
        ['display', 'message', 'labelsLayoutHint', 'A4 com 4 etiquetas por folha ou térmica contínua, na ordem de postagem.'],
        ['display', 'message', 'noPendingLabels', 'Nenhuma etiqueta pendente'],
        ['display', 'message', 'noPrinterConfigured', 'Este aparelho não tem impressora configurada. Peça ao gestor para escolher a impressora no cadastro do aparelho.'],
        ['display', 'button', 'nothingToPrint', 'Nenhuma etiqueta pendente'],
        ['configs', 'title', 'picking', 'Separação'],
        ['configs', 'title', 'linkedDisplayAndPrinter', 'Display vinculado e impressora deste aparelho'],
        ['configs', 'title', 'preparationPrinting', 'Impressão de Preparo'],
        ['configs', 'label', 'showLabelPrintOptions', 'Mostrar opções de impressão de etiquetas'],
        ['configs', 'label', 'scanPicksAll', 'Um bip separa a quantidade toda'],
        ['configs', 'label', 'linkedDisplay', 'Display vinculado'],
        ['configs', 'label', 'printerOfDevice', 'Impressora deste aparelho'],
        ['configs', 'label', 'allowPrinterChange', 'Pode trocar de impressora?'],
        ['configs', 'label', 'autoPrintProducts', 'Imprimir produtos automaticamente'],
        ['configs', 'label', 'noLinkedDisplay', 'Nenhum display vinculado'],
        ['configs', 'label', 'noPrinterChosen', 'Nenhuma impressora escolhida'],
        ['configs', 'label', 'printerNotFound', 'não encontrada'],
        ['configs', 'label', 'currentDevice', 'Este aparelho'],
        ['configs', 'label', 'printer', 'Impressora'],
        ['configs', 'option', 'yes', 'Sim'],
        ['configs', 'option', 'no', 'Não'],
        ['configs', 'option', 'active', 'Ativo'],
        ['configs', 'option', 'inactive', 'Inativo'],
        ['configs', 'message', 'labelPrintHint', 'No display de conferência, mostra a impressão das etiquetas do Mercado Livre. Desligado, o display fica só com a conferência (TV com leitor).'],
        ['configs', 'message', 'scanPicksAllHelp', 'Na Separação, bipar um produto marca como separado tudo o que falta dele, sem perguntar a quantidade.'],
        ['configs', 'message', 'labelsGoTo', 'As etiquetas vão para'],
        ['configs', 'message', 'noLabelPrinterDisplay', 'Nenhuma impressora para as etiquetas. Escolha a impressora deste aparelho em Impressão de Preparo ou cadastre uma impressora com este aparelho como responsável.'],
        ['configs', 'message', 'noLabelPrinter', 'Nenhuma impressora para as etiquetas. Cadastre uma impressora com este aparelho como responsável.'],
        ['configs', 'message', 'saveLabelPrintError', 'Não foi possível salvar a opção de impressão de etiquetas.'],
        ['configs', 'message', 'savePickingError', 'Não foi possível salvar a opção da Separação.'],
        ['configs', 'message', 'linkedDisplayAndPrinterHelp', 'A impressora deste aparelho é usada pelo botão de imprimir e pela impressão automática do app DISPLAY. Com "Pode trocar de impressora?" em Não, o botão imprime nela sem perguntar.'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}> store, type, key, text, old default */
    private const CHANGED_TEXTS = [
        ['display', 'picking', 'unknownCode', 'Código não reconhecido', 'Código não encontrado'],
        ['display', 'picking', 'unknownCodeHint', 'Não é um produto cadastrado nem uma etiqueta pendente. Confira o código ou use a lupa para buscar pelo SKU ou nome.', 'Nenhum produto tem este código. Busque pelo SKU ou nome e associe o código ao produto certo.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the picking, labels modal and device printer screens (ui-ppc#116)';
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

        foreach (self::CHANGED_TEXTS as [$store, $type, $key, $text, $old]) {
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, :store, :type, l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1 AND translate <> :old, translate, VALUES(translate)), revised = 1",
                ['store' => $store, 'type' => $type, 'tkey' => $key, 'text' => $text, 'old' => $old]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
