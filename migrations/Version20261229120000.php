<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add cached message body columns (text, sanitized HTML, fetched timestamp)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD body_text TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD body_html TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE message ADD body_fetched_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message DROP body_fetched_at');
        $this->addSql('ALTER TABLE message DROP body_html');
        $this->addSql('ALTER TABLE message DROP body_text');
    }
}
