<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the "Sugestão do Full" screen (ui-products#77). Store `products`, type `stock`, keys `full*`.
 * `{name}` placeholders are filled by the app. A text already revised by someone is kept.
 */
final class Version20261225400000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['products', 'stock', 'fullHelp', 'O que levar do estoque da loja para o Full. ML sugere: reposição que o Mercado Livre pede (atualizada às 05:30).'],
        ['products', 'stock', 'fullHelpAllowed', 'Permitido: parte da sugestão que a regra comercial libera (limite % e teto por produto). A enviar: o permitido, sem passar do que existe na loja.'],
        ['products', 'stock', 'fullHelpStock', 'Falta na loja: a diferença entra na Sugestão de compra. No Full: saldo do ERP e, abaixo, o saldo informado pelo Mercado Livre.'],
        ['products', 'stock', 'fullColProduct', 'Produto'],
        ['products', 'stock', 'fullColSku', 'SKU'],
        ['products', 'stock', 'fullColToSend', 'A enviar'],
        ['products', 'stock', 'fullColInFull', 'No Full'],
        ['products', 'stock', 'fullColMlInFull', 'ML no Full'],
        ['products', 'stock', 'fullColRange', 'Mín / máx'],
        ['products', 'stock', 'fullColSold', 'Vendas 30 d'],
        ['products', 'stock', 'fullColMlSuggests', 'ML sugere'],
        ['products', 'stock', 'fullColAllowed', 'Permitido'],
        ['products', 'stock', 'fullColInStore', 'Na loja'],
        ['products', 'stock', 'fullColChecked', 'Conferido'],
        ['products', 'stock', 'fullProductOne', 'produto'],
        ['products', 'stock', 'fullProductMany', 'produtos'],
        ['products', 'stock', 'fullProductFallback', 'Produto {id}'],
        ['products', 'stock', 'fullSkuLabel', 'SKU {sku}'],
        ['products', 'stock', 'fullUnits', '{quantity} un'],
        ['products', 'stock', 'fullMlHint', 'ML: {quantity}'],
        ['products', 'stock', 'fullDefaultLimit', 'limite padrão {pct}%'],
        ['products', 'stock', 'fullSalesDays', 'vendas de {days} dias'],
        ['products', 'stock', 'fullCapRule', 'teto {cap}'],
        ['products', 'stock', 'fullMissingOne', 'Falta {quantity} unidade na loja'],
        ['products', 'stock', 'fullMissingMany', 'Faltam {quantity} unidades na loja'],
        ['products', 'stock', 'fullMissingGoesToPurchase', '{notice}: entra na Sugestão de compra'],
        ['products', 'stock', 'fullSee', 'Ver'],
        ['products', 'stock', 'fullSeeInPurchase', 'Ver na Sugestão de compra'],
        ['products', 'stock', 'fullBelowMinimum', 'Abaixo do mínimo no Full'],
        ['products', 'stock', 'fullSummaryLabel', 'Resumo da sugestão do Full'],
        ['products', 'stock', 'fullSearch', 'Buscar'],
        ['products', 'stock', 'fullSearchPlaceholder', 'Produto ou SKU'],
        ['products', 'stock', 'fullSortBy', 'Ordenar por'],
        ['products', 'stock', 'fullSortToSend', 'A enviar (maior primeiro)'],
        ['products', 'stock', 'fullSortSold', 'Vendas 30 dias'],
        ['products', 'stock', 'fullSortName', 'Nome do produto'],
        ['products', 'stock', 'fullOnlyToSend', 'Só com envio'],
        ['products', 'stock', 'fullUrgentFilter', 'Urgência (abaixo do mínimo no Full)'],
        ['products', 'stock', 'fullPrintList', 'Imprimir lista'],
        ['products', 'stock', 'fullCopyList', 'Copiar lista'],
        ['products', 'stock', 'fullGenerateShipment', 'Gerar envio ao Full'],
        ['products', 'stock', 'fullClose', 'Fechar'],
        ['products', 'stock', 'fullShipmentTitle', 'Envio ao Full'],
        ['products', 'stock', 'fullShipmentRoute', 'do estoque da loja para o Full'],
        ['products', 'stock', 'fullShipmentNoTransfer', 'A transferência automática da loja para o Full ainda não está disponível. Imprima ou copie a lista para separar os produtos; nada é movido no estoque.'],
        ['products', 'stock', 'fullShipmentCount', '{units} un em {count} {products}'],
        ['products', 'stock', 'fullShipmentTotal', 'Total: {count}'],
        ['products', 'stock', 'fullShipmentEmpty', 'Nenhum produto a enviar com os filtros atuais.'],
        ['products', 'stock', 'fullPrintBlocked', 'O navegador bloqueou a janela de impressão. Libere pop-ups e tente de novo.'],
        ['products', 'stock', 'fullPrintOpened', 'Lista aberta para impressão.'],
        ['products', 'stock', 'fullCopied', 'Lista copiada.'],
        ['products', 'stock', 'fullExportError', 'Não foi possível exportar a lista.'],
        ['products', 'stock', 'fullEmptyTitle', 'Nada para levar ao Full agora'],
        ['products', 'stock', 'fullEmptyFilteredTitle', 'Nenhum produto com esses filtros'],
        ['products', 'stock', 'fullEmptyNoFull', 'Nenhum produto tem estoque no Full cadastrado para esta empresa.'],
        ['products', 'stock', 'fullEmptyFiltered', 'Limpe a busca ou desligue "Urgência" para ver a lista inteira.'],
        ['products', 'stock', 'fullEmptyOnlyToSend', 'O Mercado Livre não pediu reposição que a regra libere. Desligue "Só com envio" para ver todos os produtos do Full.'],
        ['products', 'stock', 'fullClearFilters', 'Limpar filtros'],
        ['products', 'stock', 'fullShowAll', 'Ver todos do Full'],
        ['products', 'stock', 'fullErrorTitle', 'Não foi possível mostrar a sugestão do Full'],
        ['products', 'stock', 'fullErrorNoCompany', 'Nenhuma empresa selecionada. Escolha a empresa no topo da tela e tente de novo.'],
        ['products', 'stock', 'fullErrorNoCompanyDetails', 'Sem empresa selecionada: a sugestão do Full precisa do parâmetro company.'],
        ['products', 'stock', 'fullErrorIncomplete', 'A sugestão do Full não veio completa da API.'],
        ['products', 'stock', 'fullErrorLoad', 'Não foi possível carregar a sugestão do Full. Confira a conexão e tente de novo.'],
        ['products', 'stock', 'fullErrorEmptyResponse', 'Resposta vazia da API.'],
        ['products', 'stock', 'fullErrorNoItems', 'A resposta não trouxe items[].'],
        ['products', 'stock', 'fullErrorNoTotals', 'A resposta não trouxe totals.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the Full suggestion screen (ui-products#77)';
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
