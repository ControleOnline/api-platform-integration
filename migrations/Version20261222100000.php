<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the Mercado Livre "Concorrência" screen and the products notice (ui-products#55): store `products`,
 * type `competition`. A text already revised by someone is kept.
 */
final class Version20261222100000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['products', 'competition', 'title', 'Concorrência'],
        ['products', 'competition', 'mercadoLivre', 'Mercado Livre'],
        ['products', 'competition', 'intro', 'Anúncios de catálogo e o preço para ganhar. Nada aqui altera preço: o ajuste é feito depois, no produto.'],
        ['products', 'competition', 'loading', 'Carregando concorrência...'],
        ['products', 'competition', 'loadError', 'Não foi possível carregar a concorrência.'],
        ['products', 'competition', 'selectCompany', 'Selecione uma empresa.'],
        ['products', 'competition', 'retry', 'Tentar de novo'],
        ['products', 'competition', 'refresh', 'Atualizar agora'],
        ['products', 'competition', 'refreshing', 'Atualizando...'],
        ['products', 'competition', 'refreshError', 'Não conseguimos ler a concorrência agora. Os preços não foram alterados.'],
        ['products', 'competition', 'filterAll', 'Todos'],
        ['products', 'competition', 'filterLosing', 'Perdendo'],
        ['products', 'competition', 'filterSharing', 'Compartilhando 1º lugar'],
        ['products', 'competition', 'filterWinning', 'Ganhando'],
        ['products', 'competition', 'filterNoData', 'Sem dados'],
        ['products', 'competition', 'statusLosing', 'Perdendo para concorrência'],
        ['products', 'competition', 'statusSharing', 'Compartilhando 1º lugar'],
        ['products', 'competition', 'statusWinning', 'Ganhando'],
        ['products', 'competition', 'statusNoData', 'Sem dados de concorrência'],
        ['products', 'competition', 'emptyLosing', 'Nenhum anúncio perdendo agora.'],
        ['products', 'competition', 'emptyFilter', 'Nenhum anúncio neste filtro.'],
        ['products', 'competition', 'showAll', 'Ver todos os anúncios'],
        ['products', 'competition', 'staleReading', 'A última leitura tem mais de 36 horas. Use "Atualizar agora".'],
        ['products', 'competition', 'neverReadAny', 'Nenhum anúncio foi lido ainda. Use "Atualizar agora".'],
        ['products', 'competition', 'neverRead', 'Ainda não lido'],
        ['products', 'competition', 'ourPrice', 'Nosso preço'],
        ['products', 'competition', 'priceToWin', 'Preço para ganhar'],
        ['products', 'competition', 'difference', 'Diferença'],
        ['products', 'competition', 'bestCompetitor', 'Melhor concorrente'],
        ['products', 'competition', 'minimumPrice', 'Preço mínimo'],
        ['products', 'competition', 'belowMinimum', 'O preço para ganhar está abaixo do preço mínimo configurado. Ganhar exigiria vender abaixo do piso.'],
        ['products', 'competition', 'opportunities', 'Condições de oportunidade'],
        ['products', 'competition', 'lastRead', 'Última leitura'],
        ['products', 'competition', 'openProduct', 'Abrir produto'],
        ['products', 'competition', 'autoPricing', 'Preço automático'],
        ['products', 'competition', 'freeShipping', 'frete grátis'],
        ['products', 'competition', 'paidShipping', 'com frete'],
        ['products', 'competition', 'noDataNeverRead', 'Ainda não lido. Use "Atualizar agora".'],
        ['products', 'competition', 'noDataNotInCatalog', 'Anúncio fora do catálogo ou sem preço para ganhar no Mercado Livre. Sem dados de concorrência, não está ganhando.'],
        ['products', 'competition', 'noDataGeneric', 'Sem dados de concorrência para este anúncio.'],
        ['products', 'competition', 'bannerOne', 'anúncio perdendo para a concorrência'],
        ['products', 'competition', 'bannerMany', 'anúncios perdendo para a concorrência'],
        ['products', 'competition', 'bannerAction', 'Ver'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the Mercado Livre competition screen';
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
