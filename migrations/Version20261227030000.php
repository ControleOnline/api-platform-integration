<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the Gestor dashboard and of the Android dashboard widget (app-community#2253).
 *
 * The widget configuration page and the native widget take every text from the translator, store
 * `configs`, type `dashboard_widget`, with the pt-BR text as the key (app dashboardWidgetTexts.js). The
 * dashboard cards and periods read `configs` rows by key (`metric`, `metric_hint`, `period`, ...), and
 * /translates/resolve had auto-created those as English key text ("Closed Sales", revised = 0).
 *
 * 1. Main tenant: each row is inserted as revised; an existing unrevised row gets the pt-BR text, a
 *    revised one is kept.
 * 2. Other tenants: unrevised pt-BR rows of the same store/type/key get the pt-BR text; revised rows stay.
 * Keys are at most 64 characters (live `translate_key` column).
 */
final class Version20261227030000 extends AbstractMigration
{
    /** [type, key, pt-BR text], store configs. */
    private const ROWS = [
        ['dashboard_widget', 'Widget do painel', 'Widget do painel'],
        ['dashboard_widget', 'Toque e segure na tela inicial do Android e escolha Widgets.', 'Toque e segure na tela inicial do Android e escolha Widgets.'],
        ['dashboard_widget', 'Arraste o widget deste app; a configuração abre sozinha.', 'Arraste o widget deste app; a configuração abre sozinha.'],
        ['dashboard_widget', 'Escolha o que este widget mostra.', 'Escolha o que este widget mostra.'],
        ['dashboard_widget', 'As opções são as mesmas informações do painel inicial.', 'As opções são as mesmas informações do painel inicial.'],
        ['dashboard_widget', 'Informações', 'Informações'],
        ['dashboard_widget', 'Até {max}. A ordem do toque é a ordem no widget.', 'Até {max}. A ordem do toque é a ordem no widget.'],
        ['dashboard_widget', 'A primeira fica em destaque, com gráfico e variação.', 'A primeira fica em destaque, com gráfico e variação.'],
        ['dashboard_widget', 'total atual', 'total atual'],
        ['dashboard_widget', '“Total atual” não depende do período.', '“Total atual” não depende do período.'],
        ['dashboard_widget', 'Seu perfil não tem acesso a nenhuma informação do painel.', 'Seu perfil não tem acesso a nenhuma informação do painel.'],
        ['dashboard_widget', 'Período', 'Período'],
        ['dashboard_widget', 'Hoje', 'Hoje'],
        ['dashboard_widget', 'Últimos 7 dias', 'Últimos 7 dias'],
        ['dashboard_widget', 'Todo o período', 'Todo o período'],
        ['dashboard_widget', 'Empresa', 'Empresa'],
        ['dashboard_widget', 'Acompanhar a empresa escolhida no app', 'Acompanhar a empresa escolhida no app'],
        ['dashboard_widget', 'Cancelar', 'Cancelar'],
        ['dashboard_widget', 'Salvar widget', 'Salvar widget'],
        ['dashboard_widget', 'Salvando…', 'Salvando…'],
        ['dashboard_widget', 'Tentar de novo', 'Tentar de novo'],
        ['dashboard_widget', 'Não foi possível carregar as informações do painel.', 'Não foi possível carregar as informações do painel.'],
        ['dashboard_widget', 'Não foi possível salvar.', 'Não foi possível salvar.'],
        ['dashboard_widget', 'Este widget não está mais na tela inicial.', 'Este widget não está mais na tela inicial.'],
        ['dashboard_widget', 'Escolha ao menos uma informação.', 'Escolha ao menos uma informação.'],
        ['dashboard_widget', 'Escolha a empresa.', 'Escolha a empresa.'],
        ['dashboard_widget', 'Entre no app para ver o painel', 'Entre no app para ver o painel'],
        ['dashboard_widget', 'Toque para entrar', 'Toque para entrar'],
        ['dashboard_widget', 'Escolha o que este widget mostra', 'Escolha o que este widget mostra'],
        ['dashboard_widget', 'Toque para configurar', 'Toque para configurar'],
        ['dashboard_widget', 'Atualizar', 'Atualizar'],
        ['dashboard_widget', 'Atualizando…', 'Atualizando…'],
        ['dashboard_widget', 'Atualizado {time}', 'Atualizado {time}'],
        ['dashboard_widget', 'Desatualizado · {time}', 'Desatualizado · {time}'],
        ['dashboard_widget', 'Sem conexão', 'Sem conexão'],
        ['dashboard_widget', 'Sem conexão · dados de {time}', 'Sem conexão · dados de {time}'],
        ['dashboard_widget', 'Indisponível no momento', 'Indisponível no momento'],
        ['dashboard_widget', 'Indisponível agora · dados de {time}', 'Indisponível agora · dados de {time}'],
        ['dashboard_widget', '{title} · indisponível', '{title} · indisponível'],
        ['dashboard_widget', 'Uma informação saiu do painel: reconfigure', 'Uma informação saiu do painel: reconfigure'],
        ['dashboard_widget', 'vs. ontem', 'vs. ontem'],
        ['dashboard_widget', 'vs. 7 dias antes', 'vs. 7 dias antes'],
        ['period', 'today', 'Hoje'],
        ['period', 'last_7_days', 'Últimos 7 dias'],
        ['period', 'all_time', 'Todo o período'],
        ['period_suffix', 'today', 'hoje'],
        ['period_suffix', 'last_7_days', 'nos últimos 7 dias'],
        ['period_suffix', 'all_time', 'em todo o período'],
        ['metric', 'closed_sales', 'Vendas fechadas'],
        ['metric', 'orders', 'Pedidos'],
        ['metric', 'in_progress', 'Em andamento'],
        ['metric', 'clients', 'Clientes'],
        ['metric_hint', 'closed_sales_by_order_date', 'Vendas fechadas pela data do pedido'],
        ['metric_hint', 'all_types_by_order_date', 'Todos os tipos, pela data do pedido'],
        ['metric_hint', 'open_sale_orders', 'Pedidos de venda abertos'],
        ['metric_hint', 'clients_linked_to_company', 'Clientes vinculados à empresa'],
        ['error', 'load_orders', 'Não foi possível carregar os pedidos.'],
        ['error', 'load_open_orders', 'Não foi possível carregar os pedidos abertos.'],
        ['error', 'load_sales', 'Não foi possível carregar as vendas.'],
        ['error', 'sales_summary_missing', 'Resumo indisponível.'],
        ['error', 'card_unavailable', 'Esta informação saiu do painel.'],
        ['message', 'no_sales_in_period', 'Nenhuma venda concluída no período.'],
        ['message', 'series_unavailable', 'A API não retornou a série do período.'],
        ['message', 'waiting_menus', 'Aguardando os menus disponíveis para seu perfil.'],
        ['label', 'period', 'Período'],
        ['button_title', 'results', 'Resultados'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the dashboard cards and the Android dashboard widget (app-community#2253)';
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
                 SELECT p.id, 'configs', :type, l.id, :key, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = 'configs' AND t.type = :type AND t.translate_key = :key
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
