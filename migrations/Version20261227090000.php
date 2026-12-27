<?php

declare(strict_types=1);

namespace DoctrineMigrations\Integration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Product assistant (app-community#2141, api-platform-integration#564): turns the floating assistant on for
 * Empório Jagunços (people 21) in the PCP app (APP_TYPE PPC), Kim's initial example. Every other company and
 * app stays off (ProductAssistantRules default). Only inserts when the company exists and has no
 * `product-assistant` config yet, so a setting saved on the screen is never overwritten.
 */
final class Version20261227090000 extends AbstractMigration
{
    private const COMPANY_ID = 21;
    private const VALUE = '{"apps":{"PPC":{"enabled":true,"can_close":false,"overlay":false,"items":{'
        . '"stock":{"enabled":true,"tab":"summary"},"purchased":{"enabled":true,"tab":"summary"},'
        . '"suggestion":{"enabled":true,"tab":"summary"},"addresses":{"enabled":true,"tab":"summary"},'
        . '"suppliers":{"enabled":true,"tab":"details"},"last_purchases":{"enabled":true,"tab":"details"}}}}}';

    public function getDescription(): string
    {
        return 'Product assistant on for Empório Jagunços (21) in the PCP app (app-community#2141)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO config (people_id, config_key, context, visibility, config_value, module_id)
             SELECT p.id, 'product-assistant', NULL, 'private', ?, (SELECT m.id FROM module m WHERE m.name = 'ui-ppc' LIMIT 1)
               FROM people p
              WHERE p.id = ?
                AND NOT EXISTS (SELECT 1 FROM config c WHERE c.people_id = p.id AND c.config_key = 'product-assistant')",
            [self::VALUE, self::COMPANY_ID]
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "DELETE FROM config WHERE people_id = ? AND config_key = 'product-assistant' AND config_value = ?",
            [self::COMPANY_ID, self::VALUE]
        );
    }
}
