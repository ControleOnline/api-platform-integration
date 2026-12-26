<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A paid Mercado Livre sale is a closed sale (api-platform-integration#349): dashboards and reports read
 * status.real_status = 'closed' as "sold", so "Vendas fechadas hoje" stayed empty until delivery.
 *
 * In every tenant, the order statuses with the ML stage labels get the new real_status, but only when every
 * order using them is a Mercado Livre order (a status shared with another app is left as it is):
 *  - paid, ready to ship, shipped, full, shipped by full → closed
 *  - not delivered → pending
 * down() puts them back to open.
 */
final class Version20261226190000 extends AbstractMigration
{
    private const CLOSED = ['paid', 'ready to ship', 'shipped', 'full', 'shipped by full'];
    private const PENDING = ['not delivered'];

    public function getDescription(): string
    {
        return 'Mercado Livre: paid sale = closed real_status (integration#349)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->ready()) {
            $this->addSql('SELECT 1');
            return;
        }
        $this->update(self::CLOSED, 'closed', 'open');
        $this->update(self::PENDING, 'pending', 'open');
    }

    public function down(Schema $schema): void
    {
        if (!$this->ready()) {
            $this->addSql('SELECT 1');
            return;
        }
        $this->update(self::CLOSED, 'open', 'closed');
        $this->update(self::PENDING, 'open', 'pending');
    }

    private function ready(): bool
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('status', 'orders')"
        ) === 2;
    }

    /** @param list<string> $labels */
    private function update(array $labels, string $to, string $from): void
    {
        foreach ($labels as $label) {
            $this->addSql(
                "UPDATE status s
                    SET s.real_status = :to
                  WHERE s.context = 'order' AND s.status = :label AND s.real_status = :from
                    AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.status_id = s.id AND (o.app IS NULL OR o.app <> 'MercadoLivre'))",
                ['to' => $to, 'label' => $label, 'from' => $from]
            );
        }
    }
}
