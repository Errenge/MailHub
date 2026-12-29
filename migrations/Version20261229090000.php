<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add indexes for unified inbox and folder message lists';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_folder_role_active ON folder (role, active)');
        $this->addSql('CREATE INDEX idx_message_folder_date ON message (folder_id, date)');
        $this->addSql('CREATE INDEX idx_message_list_date ON message ((CASE WHEN date IS NULL THEN 1 ELSE 0 END), date DESC, created_at DESC, id DESC)');
        $this->addSql('CREATE INDEX idx_message_unread_list_date ON message ((CASE WHEN date IS NULL THEN 1 ELSE 0 END), date DESC, created_at DESC, id DESC) WHERE is_read = false');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_unread_list_date');
        $this->addSql('DROP INDEX idx_message_list_date');
        $this->addSql('DROP INDEX idx_message_folder_date');
        $this->addSql('DROP INDEX idx_folder_role_active');
    }
}
