<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the stock screens (ui-products#76): movement history, balances, purchase suggestions,
 * locations and the Movimentar / Editar saldo modals. Store `products`, type `stock`. `{name}` placeholders are
 * filled by the app. A text already revised by someone is kept. The translate column holds 255 characters, so long
 * help texts come in parts (suggestionsHelp + suggestionsHelpMore, locationsHelp + locationsHelpMore).
 */
final class Version20261225200000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['products', 'stock', 'typeSales', 'Vendas'],
        ['products', 'stock', 'typeSalesHelp', 'Estoque disponível para venda.'],
        ['products', 'stock', 'typeInternal', 'Interno'],
        ['products', 'stock', 'typeInternalHelp', 'Uso interno da empresa, fora da venda.'],
        ['products', 'stock', 'typeConsignment', 'Consignação'],
        ['products', 'stock', 'typeConsignmentHelp', 'Mercadoria de terceiros ou em poder de terceiros.'],
        ['products', 'stock', 'typeDamaged', 'Avariado'],
        ['products', 'stock', 'typeDamagedHelp', 'Itens com defeito ou danificados, fora da venda.'],
        ['products', 'stock', 'typeFulfillment', 'Full (marketplace)'],
        ['products', 'stock', 'typeFulfillmentShort', 'Full'],
        ['products', 'stock', 'typeFulfillmentHelp', 'Estoque no armazém do marketplace; só informativo, não soma no estoque próprio.'],
        ['products', 'stock', 'typeNone', 'Sem tipo'],
        ['products', 'stock', 'allTypes', 'Todos os tipos'],
        ['products', 'stock', 'defaultInMark', 'Padrão de entrada'],
        ['products', 'stock', 'defaultOutMark', 'Padrão de saída'],
        ['products', 'stock', 'movementSale', 'Venda'],
        ['products', 'stock', 'movementPurchase', 'Compra'],
        ['products', 'stock', 'movementEstimatedPurchase', 'Compra estimada'],
        ['products', 'stock', 'movementTransfer', 'Transferência'],
        ['products', 'stock', 'movementLoss', 'Perda'],
        ['products', 'stock', 'allMovementTypes', 'Todos'],
        ['products', 'stock', 'periodAll', 'Todo o período'],
        ['products', 'stock', 'periodLast7', 'Últimos 7 dias'],
        ['products', 'stock', 'periodLast30', 'Últimos 30 dias'],
        ['products', 'stock', 'periodLast90', 'Últimos 90 dias'],
        ['products', 'stock', 'periodLastWeek', 'Última semana'],
        ['products', 'stock', 'periodLastMonth', 'Último mês'],
        ['products', 'stock', 'periodCustom', 'Personalizado'],
        ['products', 'stock', 'directionAll', 'Entradas e saídas'],
        ['products', 'stock', 'directionIn', 'Só entradas'],
        ['products', 'stock', 'directionOut', 'Só saídas'],
        ['products', 'stock', 'directionEntry', 'Entrada'],
        ['products', 'stock', 'directionExit', 'Saída'],
        ['products', 'stock', 'locationFallback', 'Local #{id}'],
        ['products', 'stock', 'productFallback', 'Produto #{id}'],
        ['products', 'stock', 'orderNumber', 'Pedido #{id}'],
        ['products', 'stock', 'noSupplier', 'Sem fornecedor'],
        ['products', 'stock', 'noLocation', 'Sem local'],
        ['products', 'stock', 'suggestionNoData', 'A API não devolveu dados da sugestão de compra.'],
        ['products', 'stock', 'suggestionNoGroups', 'A resposta da API veio sem a lista de fornecedores (groups).'],
        ['products', 'stock', 'updateDraftOne', 'Atualizar pedido {id} (rascunho)'],
        ['products', 'stock', 'updateDraftMany', 'Atualizar {count} pedidos (rascunho)'],
        ['products', 'stock', 'createPurchaseOrder', 'Criar pedido de compra'],
        ['products', 'stock', 'titleLocations', 'Locais de estoque'],
        ['products', 'stock', 'titleBalances', 'Saldos de estoque · {name}'],
        ['products', 'stock', 'linkPurchaseSuggestions', 'Sugestões de compra'],
        ['products', 'stock', 'linkFullSuggestion', 'Sugestão do Full'],
        ['products', 'stock', 'linkMovementHistory', 'Histórico de movimentações'],
        ['products', 'stock', 'linkProductsWithoutLocation', 'Produtos sem local'],
        ['products', 'stock', 'losses', 'Perdas'],
        ['products', 'stock', 'transfers', 'Transferências'],
        ['products', 'stock', 'movementsHelp', 'Cada linha é um item de pedido que entrou ou saiu de um local de estoque. O tipo vem do pedido (venda, compra, compra estimada, transferência ou perda). Com um local escolhido, + é entrada nele e − é saída dele.'],
        ['products', 'stock', 'balancesHelp', 'Saldo de cada produto neste local. Vendas = vendido e ainda não entregue; Pedidos = compras em aberto; Trânsito = transferências a caminho. No Full, "No Mercado Livre" é o saldo informado pelo marketplace. Valor que a API não informou aparece como "—".'],
        ['products', 'stock', 'suggestionsHelp', 'Produtos para comprar pelas vendas do período, ordenados pelo lucro e agrupados por fornecedor.'],
        ['products', 'stock', 'suggestionsHelpMore', 'A quantidade cobre o máximo do estoque próprio e o próximo envio ao Full, menos o saldo e as compras em aberto. O pedido gerado fica como rascunho, um por fornecedor.'],
        ['products', 'stock', 'locationsHelp', 'Locais onde o estoque fica guardado. O tipo define o uso: Vendas e Interno contam como estoque próprio, Consignação e Avariado ficam separados, e Full (marketplace) é o depósito do Mercado Livre, só informativo.'],
        ['products', 'stock', 'locationsHelpMore', '"Padrão de entrada" e "Padrão de saída" não são tipos: marcam o local que algum produto usa como padrão.'],
        ['products', 'stock', 'helpButton', 'Ajuda sobre esta tela'],
        ['products', 'stock', 'retry', 'Tentar novamente'],
        ['products', 'stock', 'technicalDetails', 'Detalhes técnicos'],
        ['products', 'stock', 'loading', 'Carregando…'],
        ['products', 'stock', 'search', 'Buscar'],
        ['products', 'stock', 'clearSearch', 'Limpar busca'],
        ['products', 'stock', 'removeFilter', 'Remover filtro {name}'],
        ['products', 'stock', 'clearFilters', 'Limpar filtros'],
        ['products', 'stock', 'loadErrorHint', 'Confira a conexão e tente de novo. Se continuar, envie os detalhes técnicos ao suporte.'],
        ['products', 'stock', 'close', 'Fechar'],
        ['products', 'stock', 'cancel', 'Cancelar'],
        ['products', 'stock', 'save', 'Salvar'],
        ['products', 'stock', 'edit', 'Editar'],
        ['products', 'stock', 'apply', 'Aplicar'],
        ['products', 'stock', 'unitProduct', 'produto'],
        ['products', 'stock', 'unitProducts', 'produtos'],
        ['products', 'stock', 'unitMovement', 'movimentação'],
        ['products', 'stock', 'unitMovements', 'movimentações'],
        ['products', 'stock', 'unitLocation', 'local'],
        ['products', 'stock', 'unitLocations', 'locais'],
        ['products', 'stock', 'colDate', 'Data'],
        ['products', 'stock', 'colProduct', 'Produto'],
        ['products', 'stock', 'colType', 'Tipo'],
        ['products', 'stock', 'colLocation', 'Local'],
        ['products', 'stock', 'colQuantity', 'Quantidade'],
        ['products', 'stock', 'colSku', 'SKU'],
        ['products', 'stock', 'colAvailable', 'Disponível'],
        ['products', 'stock', 'colExternalStock', 'No Mercado Livre'],
        ['products', 'stock', 'colSales', 'Vendas'],
        ['products', 'stock', 'colPurchases', 'Pedidos'],
        ['products', 'stock', 'colTransit', 'Trânsito'],
        ['products', 'stock', 'colMinimum', 'Mínimo'],
        ['products', 'stock', 'colMaximum', 'Máximo'],
        ['products', 'stock', 'colSupplier', 'Fornecedor'],
        ['products', 'stock', 'colStock', 'Estoque'],
        ['products', 'stock', 'colSold', 'Vendidos'],
        ['products', 'stock', 'colProfit', 'Lucro'],
        ['products', 'stock', 'colBuy', 'Comprar'],
        ['products', 'stock', 'colProducts', 'Produtos'],
        ['products', 'stock', 'colDefault', 'Padrão'],
        ['products', 'stock', 'filterLocation', 'Local'],
        ['products', 'stock', 'filterType', 'Tipo'],
        ['products', 'stock', 'filterDirection', 'Entrada/saída'],
        ['products', 'stock', 'filterPeriod', 'Período'],
        ['products', 'stock', 'filterSupplier', 'Fornecedor'],
        ['products', 'stock', 'allLocations', 'Todos os locais'],
        ['products', 'stock', 'allSuppliers', 'Todos os fornecedores'],
        ['products', 'stock', 'belowMinimum', 'Abaixo do mínimo'],
        ['products', 'stock', 'openSales', 'Com vendas em aberto'],
        ['products', 'stock', 'autoManage', 'Auto gestão'],
        ['products', 'stock', 'onlyNeeded', 'Só o que precisa comprar'],
        ['products', 'stock', 'movementsLoadError', 'Não foi possível carregar o histórico'],
        ['products', 'stock', 'movementsEmpty', 'Nenhuma movimentação com estes filtros'],
        ['products', 'stock', 'movementsEmptyHint', 'Compras, vendas, transferências e perdas com local de estoque aparecem aqui. Limpe os filtros para ver todo o histórico.'],
        ['products', 'stock', 'locationHistory', 'Histórico de movimentações deste local'],
        ['products', 'stock', 'move', 'Movimentar'],
        ['products', 'stock', 'editBalance', 'Editar saldo'],
        ['products', 'stock', 'balancesLoadError', 'Não foi possível carregar os saldos'],
        ['products', 'stock', 'noInventoryEmpty', 'Todos os produtos têm local'],
        ['products', 'stock', 'noInventoryEmptyHint', 'Todos os produtos ativos já estão vinculados a um local de estoque.'],
        ['products', 'stock', 'balancesEmptyFiltered', 'Nenhum produto com estes filtros'],
        ['products', 'stock', 'balancesEmptyFilteredHint', 'Desligue os filtros para ver todos os saldos.'],
        ['products', 'stock', 'balancesEmpty', 'Nenhum produto neste local'],
        ['products', 'stock', 'balancesEmptyHint', 'Os saldos aparecem quando um produto entra neste local por compra ou transferência.'],
        ['products', 'stock', 'skuValue', 'SKU {sku}'],
        ['products', 'stock', 'availableShort', 'disponível'],
        ['products', 'stock', 'externalStockValue', 'No Mercado Livre: {quantity}'],
        ['products', 'stock', 'movementTitle', 'Movimentação'],
        ['products', 'stock', 'currentBalance', 'Saldo atual'],
        ['products', 'stock', 'goToPurchase', 'Ir para Compra'],
        ['products', 'stock', 'goToTransfer', 'Ir para Transferência'],
        ['products', 'stock', 'confirm', 'Confirmar'],
        ['products', 'stock', 'transferInfo', 'Você será direcionado para o carrinho de transferências com este produto pré-selecionado.'],
        ['products', 'stock', 'invalidQuantity', 'Informe uma quantidade válida'],
        ['products', 'stock', 'movementError', 'Erro na movimentação'],
        ['products', 'stock', 'openPurchaseError', 'Não foi possível abrir a tela de compras.'],
        ['products', 'stock', 'openTransferError', 'Não foi possível abrir a tela de transferências.'],
        ['products', 'stock', 'editLimitsTitle', 'Editar limites'],
        ['products', 'stock', 'editLimitsInfo', 'Vendas, pedidos e trânsito são atualizados automaticamente pelo sistema.'],
        ['products', 'stock', 'saveError', 'Erro ao salvar'],
        ['products', 'stock', 'printRequested', 'Impressão solicitada.'],
        ['products', 'stock', 'printError', 'Não foi possível imprimir.'],
        ['products', 'stock', 'draftsWithoutSupplier', '; {count} produto(s) sem fornecedor'],
        ['products', 'stock', 'draftsCreated', '{count} pedido(s) de compra em rascunho{missing}.'],
        ['products', 'stock', 'draftsNothing', 'Nada a comprar agora{missing}.'],
        ['products', 'stock', 'draftsError', 'Não foi possível gerar o pedido de compra.'],
        ['products', 'stock', 'mark', 'Marcar'],
        ['products', 'stock', 'unmark', 'Desmarcar'],
        ['products', 'stock', 'salesPeriod', 'vendas de {from} a {to}'],
        ['products', 'stock', 'dateFrom', 'De'],
        ['products', 'stock', 'dateTo', 'até'],
        ['products', 'stock', 'dateStart', 'Data inicial'],
        ['products', 'stock', 'dateEnd', 'Data final'],
        ['products', 'stock', 'datePlaceholder', 'AAAA-MM-DD'],
        ['products', 'stock', 'suggestionsLoadError', 'Não foi possível mostrar as sugestões'],
        ['products', 'stock', 'suggestionsEmpty', 'Nada para comprar agora'],
        ['products', 'stock', 'suggestionsEmptyHint', 'Nenhum produto ficou abaixo do necessário. Desligue "Só o que precisa comprar" para ver todos os vendidos.'],
        ['products', 'stock', 'suggestionsNoSales', 'Nenhuma venda no período'],
        ['products', 'stock', 'suggestionsNoSalesHint', 'Escolha um período maior.'],
        ['products', 'stock', 'showAllSold', 'Ver todos os vendidos'],
        ['products', 'stock', 'selectionSummaryOne', '{count} produto marcado · {units} un · {cost}'],
        ['products', 'stock', 'selectionSummaryMany', '{count} produtos marcados · {units} un · {cost}'],
        ['products', 'stock', 'buySelected', 'Comprar marcados'],
        ['products', 'stock', 'groupSummary', '{count} a comprar · lucro {profit}'],
        ['products', 'stock', 'markedToBuy', 'Marcado para comprar'],
        ['products', 'stock', 'notMarked', 'Não marcado'],
        ['products', 'stock', 'upToDate', 'Em dia'],
        ['products', 'stock', 'suggestionStockLine', '{stock} no estoque · mín {minimum} · máx {maximum}'],
        ['products', 'stock', 'suggestionSalesLine', 'Vendidos {sold} · lucro {profit}'],
        ['products', 'stock', 'suggestionCost', 'custo {cost}'],
        ['products', 'stock', 'suggestionCostEstimated', 'custo {cost} (est.)'],
        ['products', 'stock', 'suggestionFullStock', 'Full: {quantity} no Full'],
        ['products', 'stock', 'suggestionFullNoStock', 'Full: sem saldo informado'],
        ['products', 'stock', 'suggestionFullSend', 'enviar {quantity}'],
        ['products', 'stock', 'errorNoCompany', 'Nenhuma empresa selecionada. Escolha a empresa no topo da tela e tente de novo.'],
        ['products', 'stock', 'errorDateFormat', 'Informe as datas no formato AAAA-MM-DD.'],
        ['products', 'stock', 'errorSuggestionIncomplete', 'A sugestão de compra não veio completa da API.'],
        ['products', 'stock', 'errorSuggestionLoad', 'Não foi possível carregar a sugestão de compra. Confira a conexão e tente de novo.'],
        ['products', 'stock', 'locationSaved', 'Local salvo.'],
        ['products', 'stock', 'newLocation', 'Novo local'],
        ['products', 'stock', 'editLocation', 'Editar local'],
        ['products', 'stock', 'countingProducts', 'Contando produtos…'],
        ['products', 'stock', 'totalUnavailable', 'Total indisponível'],
        ['products', 'stock', 'openBalancesOf', 'Abrir saldos de {name}'],
        ['products', 'stock', 'locationsLoadError', 'Não foi possível carregar os locais'],
        ['products', 'stock', 'locationsEmptyType', 'Nenhum local deste tipo'],
        ['products', 'stock', 'locationsEmptyTypeHint', 'Troque o tipo no filtro ou veja todos os locais.'],
        ['products', 'stock', 'showAllTypes', 'Ver todos os tipos'],
        ['products', 'stock', 'locationsEmpty', 'Nenhum local de estoque'],
        ['products', 'stock', 'locationsEmptyHint', 'Crie o primeiro local para controlar os saldos.'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the stock screens (ui-products#76)';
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
