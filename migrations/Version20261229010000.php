<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * pt-BR texts of the purchase tab of the order history (ui-orders#98): store `orders`, type `label`.
 * /translates/resolve auto-creates missing keys as Title Case English (revised = 0), which the app would show.
 *
 * Same rules as Version20261227183000: main tenant row inserted as revised (a revised row is kept);
 * unrevised pt-BR rows of other tenants get the pt-BR text. Keys stay <= 64 chars, texts <= 255.
 * `orders/label/items` already means "Total da Compra", so the item count uses purchaseItem/purchaseItems.
 */
final class Version20261229010000 extends AbstractMigration
{
    /** [store, type, key, pt-BR text]. */
    private const ROWS = [
        ['orders', 'label', 'supplierPending', 'Fornecedor a definir'],
        ['orders', 'label', 'manualPurchase', 'Compra manual'],
        ['orders', 'label', 'estimatedPurchase', 'Compra estimada'],
        ['orders', 'label', 'estimatedPurchaseHelp', 'Custo calculado pelo sistema, não é uma compra feita ao fornecedor.'],
        ['orders', 'label', 'purchasesEmpty90d', 'Nenhuma compra nos últimos 90 dias'],
        ['orders', 'label', 'purchasesEmptyPeriod', 'Nenhuma compra no período selecionado'],
        ['orders', 'label', 'viewLast12Months', 'Ver últimos 12 meses'],
        ['orders', 'label', 'purchasesLoadError', 'Não foi possível carregar as compras'],
        ['orders', 'label', 'tryAgain', 'Tentar de novo'],
        ['orders', 'label', 'purchaseItem', 'item'],
        ['orders', 'label', 'purchaseItems', 'itens'],
    ];

    public function getDescription(): string
    {
        return 'pt-BR texts of the order history purchase tab orders/label (ui-orders#98)';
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

        foreach (self::ROWS as [$store, $type, $key, $text]) {
            $params = ['store' => $store, 'type' => $type, 'key' => $key, 'text' => $text];
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, :store, :type, l.id, :key, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                $params
            );
            $this->addSql(
                "UPDATE translate t JOIN language l ON l.id = t.lang_id
                 SET t.translate = :text, t.revised = 1
                 WHERE t.store = :store AND t.type = :type AND t.translate_key = :key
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
