<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add PostgreSQL full-text search vector, trigger and GIN index for messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message ADD search_vector TSVECTOR DEFAULT NULL');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION message_search_vector_update() RETURNS trigger AS $$
            DECLARE
                sender_text text;
            BEGIN
                SELECT string_agg(concat_ws(' ', elem->>'name', elem->>'email'), ' ')
                INTO sender_text
                FROM json_array_elements(coalesce(NEW.from_addresses, '[]'::json)) AS elem;

                NEW.search_vector :=
                    setweight(to_tsvector('german', coalesce(NEW.subject, '')), 'A') ||
                    setweight(to_tsvector('german', coalesce(sender_text, '')), 'B') ||
                    setweight(to_tsvector('german', coalesce(NEW.snippet, '')), 'C') ||
                    setweight(to_tsvector('german', coalesce(NEW.body_text, '')), 'D');
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql
            SQL);
        $this->addSql('CREATE TRIGGER message_search_vector_update BEFORE INSERT OR UPDATE OF subject, from_addresses, snippet, body_text ON message FOR EACH ROW EXECUTE FUNCTION message_search_vector_update()');
        $this->addSql('UPDATE message SET subject = subject');
        $this->addSql('CREATE INDEX idx_message_search_vector ON message USING GIN (search_vector)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_message_search_vector');
        $this->addSql('DROP TRIGGER IF EXISTS message_search_vector_update ON message');
        $this->addSql('DROP FUNCTION IF EXISTS message_search_vector_update()');
        $this->addSql('ALTER TABLE message DROP search_vector');
    }
}
