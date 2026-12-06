-- DocBrain — tchat persistant PostgreSQL.
-- Exécuté automatiquement par l'application (CREATE TABLE IF NOT EXISTS) ;
-- peut aussi être lancé manuellement :
--   psql "$DATABASE_URL" -f scripts/create_chat_tables.sql
--   ou : php bin/console doctrine:migrations:migrate

CREATE TABLE IF NOT EXISTS chat_sessions (
    id BIGSERIAL PRIMARY KEY,
    title TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS chat_messages (
    id BIGSERIAL PRIMARY KEY,
    session_id BIGINT NOT NULL REFERENCES chat_sessions (id) ON DELETE CASCADE,
    role TEXT NOT NULL CHECK (role IN ('user','assistant')),
    content TEXT NOT NULL,
    sources_json JSONB NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_chat_messages_session ON chat_messages (session_id, id);
CREATE INDEX IF NOT EXISTS idx_chat_sessions_updated ON chat_sessions (updated_at DESC);

-- ---- Historique par utilisateur ----
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    username TEXT NOT NULL UNIQUE,
    email TEXT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS user_id BIGINT NULL;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chat_sessions_user_id_fkey') THEN
        ALTER TABLE chat_sessions
            ADD CONSTRAINT chat_sessions_user_id_fkey
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_chat_sessions_user ON chat_sessions (user_id);

-- ---- Mode invité + compte optionnel ----
ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS guest_token VARCHAR(64) NULL;
CREATE INDEX IF NOT EXISTS idx_chat_sessions_guest_token ON chat_sessions (guest_token);

-- ---- Renommage + archivage ----
ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS is_archived BOOLEAN NOT NULL DEFAULT FALSE;
CREATE INDEX IF NOT EXISTS idx_chat_sessions_user_archived_updated ON chat_sessions (user_id, is_archived, updated_at DESC);
