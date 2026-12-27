<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the product assistant (app-community#2141, ui-ppc#138): translation store `assistant`,
 * read by ui-ppc assistantTexts.js as global.t.t('assistant', type, key). /translates/resolve auto-creates
 * missing keys as Title Case English ("Last Purchases", revised = 0), which the app would show as is.
 *
 * 1. Main tenant: each row is inserted as revised; an existing unrevised row gets the pt-BR text, a
 *    revised one is kept.
 * 2. Other tenants: unrevised pt-BR rows of the same store/type/key get the pt-BR text; revised rows stay.
 */
final class Version20261227100000 extends AbstractMigration
{
    /** [type, key, pt-BR text], store assistant. */
    private const ROWS = [
        ['title', 'assistant', 'Assistente'],
        ['title', 'summary', 'Resumo'],
        ['title', 'details', 'Detalhes'],
        ['title', 'settings', 'Assistente de produto'],
        ['title', 'whatShows', 'O que o assistente mostra'],
        ['title', 'suppliers', 'Fornecedores'],
        ['title', 'lastPurchases', 'Últimos pedidos de compra'],
        ['title', 'whereIs', 'Onde está'],
        ['title', 'howSuggestion', 'Como calculamos a sugestão'],
        ['label', 'stock', 'Em estoque'],
        ['label', 'purchased', 'Já comprado'],
        ['label', 'suggestion', 'Comprar'],
        ['label', 'addresses', 'Onde está'],
        ['label', 'suppliers', 'Fornecedores'],
        ['label', 'last_purchases', 'Últimos pedidos'],
        ['label', 'product', 'Produto'],
        ['label', 'label', 'Etiqueta'],
        ['label', 'sku', 'SKU'],
        ['label', 'ean', 'EAN'],
        ['label', 'order', 'Pedido'],
        ['label', 'labelQuantity', 'Qtd. na etiqueta'],
        ['label', 'lastPrice', 'Última compra'],
        ['label', 'leadTime', 'Prazo'],
        ['label', 'days', 'dias'],
        ['label', 'company', 'Empresa'],
        ['label', 'app', 'Aplicativo'],
        ['label', 'showButton', 'Mostrar botão'],
        ['label', 'canClose', 'Usuário pode fechar o assistente'],
        ['label', 'overlay', 'Fora do aplicativo (Android)'],
        ['label', 'overlayHint', 'Mantém o botão sobre os outros apps no Android. Em iPhone e computador, fica só dentro do app.'],
        ['label', 'tabSummary', 'Resumo'],
        ['label', 'tabDetails', 'Detalhes'],
        ['label', 'units', 'un'],
        ['label', 'noSuppliers', 'Nenhum fornecedor cadastrado'],
        ['label', 'noPurchases', 'Nenhum pedido de compra recente'],
        ['message', 'position', 'Posição = em estoque + em trânsito − reservado + já comprado'],
        ['message', 'belowMinimum', 'A posição está abaixo do mínimo: compramos até o máximo.'],
        ['message', 'enough', 'A posição cobre o mínimo: não precisa comprar agora.'],
        ['message', 'noMinimum', 'Produto sem estoque mínimo definido: sem sugestão de compra.'],
        ['message', 'notFound', 'Código não encontrado'],
        ['message', 'notFoundHint', 'Confira o código ou digite de novo.'],
        ['message', 'offline', 'Sem conexão'],
        ['message', 'offlineHint', 'Verifique a internet e tente de novo.'],
        ['message', 'loadError', 'Não foi possível consultar o produto.'],
        ['message', 'hidden', 'Assistente oculto. Para voltar, abra Menu › Assistente.'],
        ['message', 'dragToClose', 'Solte aqui para ocultar'],
        ['message', 'saved', 'Configuração salva'],
        ['message', 'saveError', 'Não foi possível salvar a configuração.'],
        ['message', 'typeCode', 'Ou digite o código'],
        ['button', 'scanAnother', 'Escanear outro'],
        ['button', 'tryAgain', 'Tentar de novo'],
        ['button', 'undo', 'Desfazer'],
        ['button', 'close', 'Fechar'],
        ['button', 'back', 'Voltar'],
        ['button', 'save', 'Salvar'],
        ['button', 'search', 'Consultar'],
        ['button', 'openScanner', 'Abrir o assistente de produto'],
        ['button', 'explain', 'Como é calculado'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the product assistant (app-community#2141)';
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

        foreach (self::ROWS as [$type, $key, $text]) {
            $params = ['type' => $type, 'key' => $key, 'text' => $text];
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'assistant', :type, l.id, :key, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = 'assistant' AND t.type = :type AND t.translate_key = :key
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
