<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tchat DocBrain : historique PAR UTILISATEUR.
 *
 *   users (id, username UNIQUE, email NULL UNIQUE, password_hash, created_at)
 *   chat_sessions.user_id -> users.id ON DELETE CASCADE (indexé)
 *
 * L'application crée/complète aussi le schéma automatiquement.
 */
final class Version20261202010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add users table and chat_sessions.user_id (ON DELETE CASCADE, indexed)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    username TEXT NOT NULL UNIQUE,
    email TEXT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        $this->addSql('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS user_id BIGINT NULL');

        $this->addSql(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chat_sessions_user_id_fkey') THEN
        ALTER TABLE chat_sessions
            ADD CONSTRAINT chat_sessions_user_id_fkey
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
    END IF;
END $$;
SQL);

        $this->addSql('CREATE INDEX IF NOT EXISTS idx_chat_sessions_user ON chat_sessions (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_sessions DROP CONSTRAINT IF EXISTS chat_sessions_user_id_fkey');
        $this->addSql('DROP INDEX IF EXISTS idx_chat_sessions_user');
        $this->addSql('ALTER TABLE chat_sessions DROP COLUMN IF EXISTS user_id');
        $this->addSql('DROP TABLE IF EXISTS users');
    }
}
