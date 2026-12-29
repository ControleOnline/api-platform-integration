<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the customizable dashboard board (ui-report#15, app-community#2255 block 4):
 * translation store `report`, type `dashboard`, read by ui-report dashboardBoardTexts.js as
 * global.t.t('report', 'dashboard', key). /translates/resolve auto-creates missing keys as Title Case
 * English (revised = 0), which the app would show as is. Same fixture as dashboardBoardTexts.js PT_BR.
 *
 * 1. Main tenant: each row is inserted as revised; an existing unrevised row gets the pt-BR text, a
 *    revised one is kept.
 * 2. Other tenants: unrevised pt-BR rows of the same store/type/key get the pt-BR text; revised rows stay.
 */
final class Version20261229020000 extends AbstractMigration
{
    /** [key, pt-BR text], store report, type dashboard. */
    private const ROWS = [
        ['title_home', 'Painel geral'],
        ['title_section', 'Painel'],
        ['section_sales', 'Vendas'],
        ['section_products', 'Produtos'],
        ['section_customers', 'Clientes'],
        ['section_financial', 'Financeiro'],
        ['section_suppliers', 'Fornecedores'],
        ['period_today', 'Hoje'],
        ['period_7d', '7 dias'],
        ['period_30d', '30 dias'],
        ['period_month', 'Mês atual'],
        ['period_now', 'agora'],
        ['updated_at', 'Atualizado às'],
        ['refresh', 'Atualizar'],
        ['help', 'Ajuda'],
        ['help_text', 'Cada quadro mostra o valor do período escolhido e a variação em relação ao período anterior. Toque em um quadro para abrir a lista já filtrada.'],
        ['help_pending', 'Quadros com alerta contam tarefas pendentes agora, sem período.'],
        ['close', 'Fechar'],
        ['customize', 'Personalizar'],
        ['cancel', 'Cancelar'],
        ['save', 'Salvar'],
        ['saved', 'Layout salvo para você nesta empresa.'],
        ['save_failed', 'Não foi possível salvar o layout. Tente de novo.'],
        ['add_card', 'Adicionar quadro'],
        ['all_added', 'Todos os quadros já estão no painel.'],
        ['restore_default', 'Restaurar padrão'],
        ['restore_confirm_title', 'Restaurar o padrão?'],
        ['restore_confirm_text', 'O painel volta a mostrar todos os quadros, na ordem e no tamanho originais.'],
        ['restore_confirm', 'Restaurar'],
        ['remove_card', 'Remover quadro'],
        ['move_before', 'Mover para trás'],
        ['move_after', 'Mover para frente'],
        ['drag_card', 'Arraste para mover'],
        ['card_size', 'Tamanho'],
        ['empty_board_title', 'Seu painel está vazio'],
        ['empty_board_text', 'Adicione quadros ou restaure o padrão.'],
        ['no_data', 'Sem dados no período'],
        ['nothing_pending', 'Nada pendente'],
        ['card_error', 'Não foi possível carregar este quadro.'],
        ['card_unavailable', 'Quadro indisponível.'],
        ['retry', 'Tentar de novo'],
        ['offline', 'Sem conexão · dados de'],
        ['offline_title', 'Sem conexão. Verifique a internet e tente de novo.'],
        ['no_access', 'Você não tem acesso a este painel'],
        ['load_failed', 'Não foi possível carregar o painel.'],
        ['vs_previous', 'vs período anterior'],
        ['loading', 'Carregando painel'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the customizable dashboard board (ui-report#15)';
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

        foreach (self::ROWS as [$key, $text]) {
            $params = ['key' => $key, 'text' => $text];
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'report', 'dashboard', l.id, :key, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = 'report' AND t.type = 'dashboard' AND t.translate_key = :key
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
