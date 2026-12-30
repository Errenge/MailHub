<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add OAuth token refresh failure count and retry timestamp to account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account ADD token_refresh_failure_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE account ADD token_refresh_retry_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE account DROP token_refresh_failure_count');
        $this->addSql('ALTER TABLE account DROP token_refresh_retry_at');
    }
}
