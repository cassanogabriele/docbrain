<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tchat DocBrain : persistance PostgreSQL des conversations.
 *
 *   chat_sessions (id, title, created_at, updated_at)
 *   chat_messages (id, session_id -> chat_sessions ON DELETE CASCADE,
 *                  role IN ('user','assistant'), content, sources_json NULL, created_at)
 *
 * L'application crée aussi les tables automatiquement (CREATE TABLE IF NOT EXISTS).
 */
final class Version20261202000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create chat_sessions and chat_messages tables for persistent DocBrain chat history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS chat_sessions (
    id BIGSERIAL PRIMARY KEY,
    title TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS chat_messages (
    id BIGSERIAL PRIMARY KEY,
    session_id BIGINT NOT NULL REFERENCES chat_sessions (id) ON DELETE CASCADE,
    role TEXT NOT NULL CHECK (role IN ('user','assistant')),
    content TEXT NOT NULL,
    sources_json JSONB NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        $this->addSql('CREATE INDEX IF NOT EXISTS idx_chat_messages_session ON chat_messages (session_id, id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_chat_sessions_updated ON chat_sessions (updated_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS chat_messages');
        $this->addSql('DROP TABLE IF EXISTS chat_sessions');
    }
}
