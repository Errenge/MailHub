<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add TOTP secret, enabled timestamp and hashed backup codes to app_user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD encrypted_totp_secret TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD two_factor_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD backup_codes JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP encrypted_totp_secret');
        $this->addSql('ALTER TABLE app_user DROP two_factor_enabled_at');
        $this->addSql('ALTER TABLE app_user DROP backup_codes');
    }
}
