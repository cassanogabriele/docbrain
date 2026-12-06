<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Renommage + archivage des tchats.
 *
 *   chat_sessions.is_archived BOOLEAN NOT NULL DEFAULT FALSE
 *   index (user_id, is_archived, updated_at DESC)
 */
final class Version20261202030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add chat_sessions.is_archived + index (user_id, is_archived, updated_at DESC)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS is_archived BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_chat_sessions_user_archived_updated ON chat_sessions (user_id, is_archived, updated_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_chat_sessions_user_archived_updated');
        $this->addSql('ALTER TABLE chat_sessions DROP COLUMN IF EXISTS is_archived');
    }
}
