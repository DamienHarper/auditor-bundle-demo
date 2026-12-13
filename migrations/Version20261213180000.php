<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The token of the MCP endpoint of each user (its SHA-256).
 */
final class Version20261213180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds user.mcp_token_hash, the SHA-256 of the token of the MCP endpoint.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD COLUMN mcp_token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D649C69FA79F ON "user" (mcp_token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_8D93D649C69FA79F');
        $this->addSql('ALTER TABLE "user" DROP COLUMN mcp_token_hash');
    }
}
