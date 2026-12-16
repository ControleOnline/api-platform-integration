<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Picking (separação) of the pending marketplace shipments, api-platform-integration#274:
 * order_product_picking (ledger of picked quantities per order item) and product_barcode
 * (EAN/GTIN per product and marketplace variation). Idempotent.
 */
final class Version20261216160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create order_product_picking and product_barcode (picking display)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS `order_product_picking` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `order_id` INT NOT NULL,
            `order_product_id` INT NOT NULL,
            `quantity` DOUBLE PRECISION NOT NULL,
            `idempotency_key` VARCHAR(80) NOT NULL,
            `actor_id` INT DEFAULT NULL,
            `device_origin` VARCHAR(64) DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            UNIQUE INDEX `opp_idempotency_unique` (`idempotency_key`),
            INDEX `opp_order_product_idx` (`order_product_id`),
            INDEX `opp_order_idx` (`order_id`),
            INDEX `opp_created_idx` (`created_at`),
            PRIMARY KEY (`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS `product_barcode` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `product_id` INT NOT NULL,
            `variation_id` VARCHAR(64) NOT NULL DEFAULT \'\',
            `variation` VARCHAR(255) DEFAULT NULL,
            `code` VARCHAR(64) NOT NULL,
            `source` VARCHAR(32) NOT NULL,
            `created_at` DATETIME NOT NULL,
            UNIQUE INDEX `pb_product_variation_code_unique` (`product_id`, `variation_id`, `code`),
            INDEX `pb_code_idx` (`code`),
            PRIMARY KEY (`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        // Picking history and learned barcodes are kept.
    }
}
