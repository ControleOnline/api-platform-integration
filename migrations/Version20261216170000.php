<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the Mercado Livre label cache card (ui-common#236), the new routines and the shipping
 * conference by products (ui-ppc#43, #46). A text already revised by someone is kept.
 */
final class Version20261216170000 extends AbstractMigration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> store, type, key, text */
    private const TEXTS = [
        ['configs', 'ml_tabs', 'labelCacheTitle', 'Cache de etiquetas'],
        ['configs', 'ml_tabs', 'labelCacheEnabled', 'Guardar as etiquetas no sistema'],
        ['configs', 'ml_tabs', 'labelCacheEnabledHint', 'Baixa as etiquetas dos envios prontos para imprimir antes de abrir o painel; a impressão em lote usa as guardadas'],
        ['configs', 'ml_tabs', 'labelCacheZpl', 'Guardar também o ZPL (impressora térmica)'],
        ['configs', 'ml_tabs', 'labelCacheZplHint', 'Além do PDF, guarda a etiqueta em ZPL para a impressora térmica'],
        ['configs', 'ml_tabs', 'labelCacheDays', 'Apagar etiquetas guardadas depois de (dias)'],
        ['configs', 'ml_tabs', 'labelCacheDaysHint', 'As de envios despachados, entregues ou cancelados saem na hora; as demais, depois desse prazo (padrão 15)'],
        ['configs', 'ml_tabs', 'jobLabelCache', 'Cache de etiquetas'],
        ['configs', 'ml_tabs', 'routine_mercadolivre_label_cache', 'Cache de etiquetas do Mercado Livre'],
        ['configs', 'ml_tabs', 'routine_mercadolivre_label_cache_cleanup', 'Limpeza do cache de etiquetas'],
        ['configs', 'ml_tabs', 'routine_mercadolivre_purchases_cost', 'Custo pelas compras no Mercado Livre'],
        ['display', 'title', 'shippingConference', 'Expedição · Conferência'],
        ['display', 'label', 'scannerReady', 'Leitor pronto'],
        ['display', 'label', 'unit', 'unidade'],
        ['display', 'label', 'units', 'unidades'],
        ['display', 'label', 'productOf', 'Produto'],
        ['display', 'label', 'ofShipment', 'do envio'],
        ['display', 'label', 'labelsCached', 'etiquetas já guardadas'],
        ['display', 'label', 'picked', 'Separado'],
        ['display', 'message', 'scanTheLabel', 'Bipe a etiqueta'],
        ['display', 'message', 'shipmentProductsAppearHere', 'Os produtos do envio aparecem aqui'],
        ['display', 'message', 'alreadySeparatedBefore', 'Já separado antes'],
        ['display', 'message', 'scanNextLabel', 'Bipe a próxima etiqueta'],
        ['display', 'message', 'scanProductOrNextLabel', 'Bipe o produto para tirar da lista ou a próxima etiqueta'],
        ['display', 'message', 'alertCancelledTitle', 'Venda cancelada'],
        ['display', 'message', 'alertCancelledText', 'Não embale nem envie este pacote'],
        ['display', 'message', 'alertFullTitle', 'Pedido Full'],
        ['display', 'message', 'alertFullText', 'A logística é do Mercado Livre'],
        ['display', 'message', 'alertShippedTitle', 'Pacote já enviado'],
        ['display', 'message', 'alertShippedText', 'Este envio já saiu do galpão'],
        ['display', 'message', 'alertUnknownTitle', 'Código não reconhecido'],
        ['display', 'message', 'alertUnknownText', 'Não é uma etiqueta pendente'],
        ['display', 'message', 'alertAutoDismiss', 'Some sozinho em alguns segundos ou no próximo bipe'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the label cache and the shipping conference by products';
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
