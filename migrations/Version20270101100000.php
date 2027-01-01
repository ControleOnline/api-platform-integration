<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Additional Mercado Livre listings of a product (app-community#2343): one product, many listings.
 * The listing the product already has stays in extra_data; this table holds the others, keyed by listing,
 * each with its own data. extra_data cannot hold them: one value per (field, product) and 255 characters.
 */
final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'mercadolivre_listing: several Mercado Livre listings per product (app-community#2343)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS `mercadolivre_listing` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `item_id` varchar(32) NOT NULL,
  `origin_product_id` int(11) DEFAULT NULL,
  `data` longtext NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mercadolivre_listing_item` (`company_id`,`item_id`),
  KEY `mercadolivre_listing_item_id` (`item_id`),
  KEY `mercadolivre_listing_product` (`product_id`),
  KEY `mercadolivre_listing_origin` (`origin_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        // The table holds the only copy of the listing links: it is never dropped automatically.
        $this->addSql('SELECT 1');
    }
}
