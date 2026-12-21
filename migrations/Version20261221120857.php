<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120857 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create account table for email accounts with encrypted credentials';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE account (id UUID NOT NULL, name VARCHAR(255) NOT NULL, email_address VARCHAR(320) NOT NULL, provider VARCHAR(20) NOT NULL, imap_host VARCHAR(255) NOT NULL, imap_port INT NOT NULL, imap_tls_mode VARCHAR(16) NOT NULL, smtp_host VARCHAR(255) NOT NULL, smtp_port INT NOT NULL, smtp_tls_mode VARCHAR(16) NOT NULL, auth_type VARCHAR(16) NOT NULL, encrypted_password TEXT DEFAULT NULL, encrypted_access_token TEXT DEFAULT NULL, encrypted_refresh_token TEXT DEFAULT NULL, token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, status VARCHAR(20) NOT NULL, last_synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, last_sync_error VARCHAR(500) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE account');
    }
}
