<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the "Roteamento de pedidos" card of Editar display (ui-ppc#55), store display /
 * type routing. Keys auto-created by /translates/resolve hold the formatted key in English, so an
 * unrevised text is replaced; a text already revised by someone is kept.
 */
final class Version20261220100000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string}> key, text */
    private const TEXTS = [
        ['title', 'Roteamento de pedidos'],
        ['defaultTag', 'Padrão'],
        ['helpLabel', 'Ajuda sobre roteamento de pedidos'],
        ['helpMatch', 'Um item aparece neste display quando o canal do pedido e o depósito do item estão em Sim.'],
        ['helpFull', 'Depósitos Full começam em Não porque o próprio marketplace separa e envia esses pedidos.'],
        ['loading', 'Carregando roteamento'],
        ['loadError', 'Não foi possível carregar o roteamento deste display.'],
        ['retry', 'Tentar novamente'],
        ['summary', 'Este display recebe pedidos de {channelsOn} de {channelsTotal} canais, de {inventoriesOn} de {inventoriesTotal} depósitos.'],
        ['emptyWarning', 'Nenhum pedido aparecerá neste display. Ligue ao menos um canal e um depósito para salvar.'],
        ['channels', 'Canais de venda'],
        ['warehouses', 'Depósitos'],
        ['warehouse', 'Depósito'],
        ['noWarehouses', 'Nenhum depósito cadastrado para esta empresa.'],
        ['createWarehouse', 'Cadastrar depósito'],
        ['restoreQuestion', 'Voltar ao padrão?'],
        ['restoreConfirm', 'Sim, restaurar'],
        ['cancel', 'Cancelar'],
        ['restoreDefault', 'Restaurar padrão'],
        ['fullHint', 'Full'],
        ['yes', 'Sim'],
        ['no', 'Não'],
        ['exception', 'exceção'],
        ['fineTuneTitle', 'Ajuste fino por depósito e canal'],
        ['fineTuneHelp', 'Toque numa célula para criar uma exceção. Exceção vence; sem exceção, valem canal e depósito juntos.'],
        ['emptyRoutingError', 'Ligue ao menos um canal e um depósito no roteamento de pedidos.'],
        ['queueLinkWarning', 'Display criado, mas a fila não foi vinculada automaticamente. Tente novamente.'],
        ['routingSaveError', 'Display salvo, mas o roteamento de pedidos não foi gravado. Suas escolhas foram mantidas; tente salvar de novo.'],
        ['savedSuccess', 'Configuração salva. O display já usa as novas regras.'],
        ['saving', 'Salvando...'],
        ['save', 'Salvar'],
        ['create', 'Criar'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the display routing card (ui-ppc#55)';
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
                 SELECT p.id, 'display', 'routing', l.id, :tkey, :text, 1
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
