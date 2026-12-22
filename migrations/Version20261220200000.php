<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the Mercado Livre "Preço automático" settings screen (ui-products#57): store `products`,
 * type `auto_pricing`. A text already revised by someone is kept.
 */
final class Version20261220200000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['products', 'auto_pricing', 'title', 'Preço automático'],
        ['products', 'auto_pricing', 'mercadoLivre', 'Mercado Livre'],
        ['products', 'auto_pricing', 'scopeCompany', 'Padrão da empresa'],
        ['products', 'auto_pricing', 'scopeProduct', 'Por produto'],
        ['products', 'auto_pricing', 'companyDefault', 'Padrão da empresa'],
        ['products', 'auto_pricing', 'customValue', 'Personalizado'],
        ['products', 'auto_pricing', 'useDefault', 'Usar padrão'],
        ['products', 'auto_pricing', 'help', 'Ajuda'],
        ['products', 'auto_pricing', 'on', 'Ligado'],
        ['products', 'auto_pricing', 'off', 'Desligado'],
        ['products', 'auto_pricing', 'companyScopeNote', 'Estes valores valem para todos os produtos que não tiverem configuração própria.'],
        ['products', 'auto_pricing', 'loading', 'Carregando configuração...'],
        ['products', 'auto_pricing', 'loadError', 'Não foi possível carregar a configuração.'],
        ['products', 'auto_pricing', 'selectCompany', 'Selecione uma empresa.'],
        ['products', 'auto_pricing', 'retry', 'Tentar de novo'],
        ['products', 'auto_pricing', 'saveError', 'Não foi possível salvar. Suas alterações foram mantidas.'],
        ['products', 'auto_pricing', 'fixErrors', 'Corrija os campos destacados para salvar.'],
        ['products', 'auto_pricing', 'unsavedOne', 'alteração não salva'],
        ['products', 'auto_pricing', 'unsavedMany', 'alterações não salvas'],
        ['products', 'auto_pricing', 'discard', 'Descartar'],
        ['products', 'auto_pricing', 'save', 'Salvar'],
        ['products', 'auto_pricing', 'saving', 'Salvando...'],
        ['products', 'auto_pricing', 'saved', 'Configuração salva.'],
        ['products', 'auto_pricing', 'sectionPricing', 'Preço automático'],
        ['products', 'auto_pricing', 'sectionCost', 'Custo e preço mínimo'],
        ['products', 'auto_pricing', 'sectionPromotions', 'Promoções'],
        ['products', 'auto_pricing', 'sectionFullBurn', 'Queima Full'],
        ['products', 'auto_pricing', 'sectionAds', 'Mercado Livre Ads'],
        ['products', 'auto_pricing', 'sectionCompetition', 'Concorrência'],
        ['products', 'auto_pricing', 'sectionMovements', 'Movimentos'],
        ['products', 'auto_pricing', 'pricingIntro', 'Nada de preço fixo: o preço automático trabalha sempre acima do preço mínimo.'],
        ['products', 'auto_pricing', 'enabled', 'Preço automático'],
        ['products', 'auto_pricing', 'enabledHelp', 'Quando desligado, o sistema não altera o preço deste escopo.'],
        ['products', 'auto_pricing', 'strategy', 'Estratégia no catálogo'],
        ['products', 'auto_pricing', 'strategyHelp', 'Ganhar: busca o preço para ganhar do Mercado Livre. Empatar: iguala o melhor concorrente. Otimizar lucro: fica mais caro que o catálogo e ignora a disputa.'],
        ['products', 'auto_pricing', 'strategyWin', 'Ganhar'],
        ['products', 'auto_pricing', 'strategyMatch', 'Empatar'],
        ['products', 'auto_pricing', 'strategyProfit', 'Otimizar lucro'],
        ['products', 'auto_pricing', 'profitAbovePct', 'Quanto acima do catálogo'],
        ['products', 'auto_pricing', 'profitAbovePctHelp', 'Percentual acima do preço do catálogo.'],
        ['products', 'auto_pricing', 'outsideCatalogTitle', 'Fora do catálogo'],
        ['products', 'auto_pricing', 'outsideCatalogIntro', 'Configuração separada: manter o preço mais alto, sem baixar.'],
        ['products', 'auto_pricing', 'outsideCatalogEnabled', 'Preço automático fora do catálogo'],
        ['products', 'auto_pricing', 'outsideCatalogAbovePct', 'Acima da referência de mercado'],
        ['products', 'auto_pricing', 'outsideCatalogNeverLower', 'Nunca baixar fora do catálogo'],
        ['products', 'auto_pricing', 'costIntro', 'Custo total = fornecedor + impostos + todas as taxas + frete + embalagem. Ele vale para margem, piso, preço mínimo e teto da queima Full.'],
        ['products', 'auto_pricing', 'minMarginPct', 'Margem mínima sobre o custo total'],
        ['products', 'auto_pricing', 'minMarginPctHelp', 'Preço mínimo = custo total + margem mínima.'],
        ['products', 'auto_pricing', 'costSupplier', 'Fornecedor'],
        ['products', 'auto_pricing', 'costTaxes', 'Impostos'],
        ['products', 'auto_pricing', 'costFees', 'Taxas do Mercado Livre'],
        ['products', 'auto_pricing', 'costShipping', 'Frete'],
        ['products', 'auto_pricing', 'costPackaging', 'Embalagem'],
        ['products', 'auto_pricing', 'totalCost', 'Custo total'],
        ['products', 'auto_pricing', 'costEstimatedTitle', 'Custo estimado'],
        ['products', 'auto_pricing', 'costEstimatedText', 'Sem custo total comprovado, o custo estimado não libera preço abaixo do piso conhecido.'],
        ['products', 'auto_pricing', 'minimumPrice', 'Preço mínimo'],
        ['products', 'auto_pricing', 'currentPrice', 'Preço atual de venda'],
        ['products', 'auto_pricing', 'costUnavailable', 'A composição do custo aparece quando o produto tiver anúncio e custos calculados.'],
        ['products', 'auto_pricing', 'competitionIntro', 'Aviso Perdendo para concorrência com o preço para ganhar informado pelo Mercado Livre.'],
        ['products', 'auto_pricing', 'competitionAlert', 'Mostrar aviso Perdendo para concorrência'],
        ['products', 'auto_pricing', 'competitionAutoAdjust', 'Ajustar automaticamente'],
        ['products', 'auto_pricing', 'competitionAutoAdjustHelp', 'O ajuste automático só acontece na estratégia Ganhar e nunca abaixo do preço mínimo.'],
        ['products', 'auto_pricing', 'competitionOnlyWin', 'O ajuste automático só vale com a estratégia Ganhar. Com a estratégia atual, o aviso aparece sem alterar o preço.'],
        ['products', 'auto_pricing', 'competitionWinning', 'Ganhando'],
        ['products', 'auto_pricing', 'competitionLosing', 'Perdendo para concorrência'],
        ['products', 'auto_pricing', 'competitionSharing', 'Empatado em primeiro lugar'],
        ['products', 'auto_pricing', 'priceToWin', 'Preço para ganhar'],
        ['products', 'auto_pricing', 'priceToWinBelowMinimum', 'abaixo do preço mínimo, o sistema não acompanha.'],
        ['products', 'auto_pricing', 'competitionNoData', 'Ainda sem leitura do Perdendo para concorrência para este anúncio.'],
        ['products', 'auto_pricing', 'currentMargin', 'Margem atual'],
        ['products', 'auto_pricing', 'promotionsIntro', 'Preferir baixar o preço por promoção: dá mais visibilidade. O piloto inscreve, renova e sai das promoções sozinho, respeitando o preço mínimo e o teto da queima.'],
        ['products', 'auto_pricing', 'promotionsPilot', 'Piloto automático de promoções'],
        ['products', 'auto_pricing', 'promotionsCoverage', 'Meta de anúncios em promoção'],
        ['products', 'auto_pricing', 'promotionsCoverageHelp', 'Produto fora de promoção vira alerta.'],
        ['products', 'auto_pricing', 'promotionsPreferExisting', 'Usar campanhas existentes do Mercado Livre primeiro'],
        ['products', 'auto_pricing', 'promotionsCofunded', 'Aceitar campanhas cofinanciadas'],
        ['products', 'auto_pricing', 'promotionsManual', 'Promoção manual só como exceção'],
        ['products', 'auto_pricing', 'promotionsManualHelp', 'Só para quem ficar fora das campanhas existentes, com motivo registrado.'],
        ['products', 'auto_pricing', 'promotionsRenew', 'Renovar antes de vencer'],
        ['products', 'auto_pricing', 'promotionsMaxSimultaneous', 'Máximo de promoções simultâneas'],
        ['products', 'auto_pricing', 'days', 'dias'],
        ['products', 'auto_pricing', 'discountTitle', 'Desconto e preço cheio'],
        ['products', 'auto_pricing', 'discountMin', 'Desconto mínimo'],
        ['products', 'auto_pricing', 'discountMax', 'Desconto máximo'],
        ['products', 'auto_pricing', 'discountDisplayed', 'Desconto exibido'],
        ['products', 'auto_pricing', 'raiseListPrice', 'Subir o preço cheio para promover'],
        ['products', 'auto_pricing', 'raiseListPriceMax', 'Subir o preço cheio até'],
        ['products', 'auto_pricing', 'example', 'Exemplo'],
        ['products', 'auto_pricing', 'listPrice', 'Preço cheio'],
        ['products', 'auto_pricing', 'discount', 'desconto'],
        ['products', 'auto_pricing', 'finalPrice', 'preço final'],
        ['products', 'auto_pricing', 'notFull', 'Este produto não tem anúncio no Full. A queima não se aplica.'],
        ['products', 'auto_pricing', 'noFullDateTitle', 'Sem data de entrada no Full'],
        ['products', 'auto_pricing', 'noFullDateText', 'Sem idade comprovada no Full, nenhum degrau de queima é aplicado.'],
        ['products', 'auto_pricing', 'burnTarget', 'Preço alvo da queima'],
        ['products', 'auto_pricing', 'burnFloor', 'piso'],
        ['products', 'auto_pricing', 'fullBurnIntro', 'Degrau pela faixa de idade do produto no Full (não pela data em que a queima começou). Desconto acumulado por faixa.'],
        ['products', 'auto_pricing', 'bandPrefix', 'Faixa'],
        ['products', 'auto_pricing', 'band1', 'Até 2 meses'],
        ['products', 'auto_pricing', 'band2', '2 a 4 meses'],
        ['products', 'auto_pricing', 'band3', '4 a 6 meses'],
        ['products', 'auto_pricing', 'critical', 'crítico'],
        ['products', 'auto_pricing', 'band3Daily', 'Faixa 3 baixa todos os dias'],
        ['products', 'auto_pricing', 'dailyStep', 'Baixa por dia'],
        ['products', 'auto_pricing', 'ceilingBelowCost', 'Teto: abaixo do custo total'],
        ['products', 'auto_pricing', 'ceilingBelowCostHelp', 'Nenhuma baixa, promoção ou mínimo passa deste teto, nem na faixa crítica. Custo estimado não libera o teto.'],
        ['products', 'auto_pricing', 'levelLow', 'Baixa'],
        ['products', 'auto_pricing', 'levelMedium', 'Média'],
        ['products', 'auto_pricing', 'levelHigh', 'Alta'],
        ['products', 'auto_pricing', 'currency', 'R$'],
        ['products', 'auto_pricing', 'adsIntro', 'Desligado por padrão. Só produto Full: começa na faixa 2 a 4 meses e fica mais agressivo na faixa crítica.'],
        ['products', 'auto_pricing', 'adsStartBand', 'Faixa que liga o Ads'],
        ['products', 'auto_pricing', 'adsLevel', 'Agressividade'],
        ['products', 'auto_pricing', 'adsDailyBudget', 'Orçamento diário'],
        ['products', 'auto_pricing', 'adsMonthlyCap', 'Teto de gasto mensal'],
        ['products', 'auto_pricing', 'adsMonthlyCapHelp', '0 = sem gasto.'],
        ['products', 'auto_pricing', 'adsRuleNote', 'Faixa até 2 meses nunca usa Ads. Produtos fora do Full não usam Ads por esta regra.'],
        ['products', 'auto_pricing', 'movementsIntro', 'Antes e depois de cada ação do piloto neste produto.'],
        ['products', 'auto_pricing', 'movementsEmpty', 'Nenhum movimento registrado ainda.'],
        ['products', 'auto_pricing', 'productLoadError', 'Não foi possível carregar os dados do produto.'],
        ['products', 'auto_pricing', 'product', 'Produto'],
        ['products', 'auto_pricing', 'noListing', 'Produto sem anúncio no Mercado Livre.'],
        ['products', 'auto_pricing', 'linkListing', 'Vincular anúncio'],
        ['products', 'auto_pricing', 'costProven', 'Comprovado'],
        ['products', 'auto_pricing', 'costEstimated', 'Estimado'],
        ['products', 'auto_pricing', 'fullAge', 'Idade no Full'],
        ['products', 'auto_pricing', 'outsideFull', 'Fora do Full'],
        ['products', 'auto_pricing', 'noFullDate', 'Sem data de entrada'],
        ['products', 'auto_pricing', 'promotions', 'Promoções'],
        ['products', 'auto_pricing', 'errorPercent', 'Use um percentual entre 0 e 100.'],
        ['products', 'auto_pricing', 'errorMinPromotions', 'Informe pelo menos 1 promoção.'],
        ['products', 'auto_pricing', 'errorDays', 'Informe os dias (0 ou mais).'],
        ['products', 'auto_pricing', 'errorMaxDiscount', 'O desconto máximo precisa ser maior ou igual ao mínimo.'],
        ['products', 'auto_pricing', 'errorDisplayedDiscount', 'O desconto exibido precisa ficar entre o mínimo e o máximo.'],
        ['products', 'auto_pricing', 'errorBandOrder', 'O desconto acumulado não pode ser menor que o da faixa anterior.'],
        ['products', 'auto_pricing', 'errorAmount', 'Informe um valor (0 ou mais).'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the Mercado Livre automatic pricing screen';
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
