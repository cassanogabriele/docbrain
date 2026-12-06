<?php

namespace App\Service;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Persistance des conversations du tchat DocBrain en PostgreSQL.
 *
 * Tables (créées automatiquement si absentes, cf. ensureSchema()) :
 *   chat_sessions  (id BIGSERIAL PK, title TEXT, created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ)
 *   chat_messages  (id BIGSERIAL PK, session_id BIGINT FK -> chat_sessions ON DELETE CASCADE,
 *                   role TEXT IN ('user','assistant'), content TEXT, sources_json JSONB NULL, created_at TIMESTAMPTZ)
 *
 * Un script SQL idempotent + une migration Doctrine sont aussi fournis.
 */
class ChatHistoryService
{
    public const ROLE_USER = 'user';
    public const ROLE_ASSISTANT = 'assistant';

    /** Longueur maximale du titre d'une session (caractères). */
    public const TITLE_MAX_CHARS = 50;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    // =====================================================================
    // Schéma
    // =====================================================================

    /**
     * Crée les tables si elles n'existent pas (idempotent). Exécuté
     * automatiquement avant toute opération.
     */
    public function ensureSchema(): void
    {
        $conn = $this->entityManager->getConnection();

        // utilisateurs (aussi géré par App\Security\UserAuth)
        $conn->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    username TEXT NOT NULL UNIQUE,
    email TEXT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        $conn->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS chat_sessions (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NULL REFERENCES users (id) ON DELETE CASCADE,
    guest_token VARCHAR(64) NULL,
    title TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        // colonne user_id si la table existait déjà sans elle
        $conn->executeStatement('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS user_id BIGINT NULL');
        // mode invité : jeton visiteur anonyme
        $conn->executeStatement('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS guest_token VARCHAR(64) NULL');
        $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_chat_sessions_guest_token ON chat_sessions (guest_token)');
        // archivage : défaut actif, récupérable
        $conn->executeStatement('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS is_archived BOOLEAN NOT NULL DEFAULT FALSE');
        $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_chat_sessions_user_archived_updated ON chat_sessions (user_id, is_archived, updated_at DESC)');

        // FK ON DELETE CASCADE (si absente)
        $conn->executeStatement(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chat_sessions_user_id_fkey') THEN
        ALTER TABLE chat_sessions
            ADD CONSTRAINT chat_sessions_user_id_fkey
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
    END IF;
END $$;
SQL);

        $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_chat_sessions_user ON chat_sessions (user_id)');

        $conn->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS chat_messages (
    id BIGSERIAL PRIMARY KEY,
    session_id BIGINT NOT NULL REFERENCES chat_sessions (id) ON DELETE CASCADE,
    role TEXT NOT NULL CHECK (role IN ('user','assistant')),
    content TEXT NOT NULL,
    sources_json JSONB NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);

        $conn->executeStatement(
            'CREATE INDEX IF NOT EXISTS idx_chat_messages_session ON chat_messages (session_id, id)'
        );
        $conn->executeStatement(
            'CREATE INDEX IF NOT EXISTS idx_chat_sessions_updated ON chat_sessions (updated_at DESC)'
        );
    }

    // =====================================================================
    // Sessions
    // =====================================================================

    /** Crée une session et renvoie son id. */
    public function createSession(string $title, ?int $userId = null, ?string $guestToken = null): int
    {
        $this->ensureSchema();
        $conn = $this->entityManager->getConnection();

        // SÉCURITÉ user_id : id RÉEL dans `users`, jamais codé en dur.
        // Si l'utilisateur n'existe pas / n'est pas connecté -> user_id NULL (invité).
        if ($userId !== null) {
            if ($userId <= 0) {
                $userId = null;
            } else {
                $exists = $conn->fetchOne(
                    'SELECT 1 FROM users WHERE id = :id',
                    ['id' => $userId],
                    ['id' => ParameterType::INTEGER]
                );
                if ($exists === false || $exists === null) {
                    $userId = null;   // pas de violation chat_sessions_user_id_fkey
                }
            }
        }

        // connecté => user_id, guest_token NULL ; invité => user_id NULL + guest_token
        if ($userId !== null) {
            $guestToken = null;
        }

        $id = $conn->fetchOne(
            'INSERT INTO chat_sessions (user_id, guest_token, title, is_archived, created_at, updated_at)
             VALUES (:user_id, :guest_token, :title, FALSE, NOW(), NOW()) RETURNING id',
            ['user_id' => $userId, 'guest_token' => $guestToken, 'title' => $title],
            [
                'user_id' => $userId === null ? ParameterType::NULL : ParameterType::INTEGER,
                'guest_token' => $guestToken === null ? ParameterType::NULL : ParameterType::STRING,
            ]
        );

        return (int) $id;
    }

    /** Titre dérivé du 1er message : 50 premiers caractères (espaces normalisés). */
    public function titleFromQuestion(string $question, int $max = self::TITLE_MAX_CHARS): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $question) ?? $question);
        if ($t === '') {
            return 'Nouvelle conversation';
        }
        return mb_substr($t, 0, $max);
    }

    public function sessionExists(int $id, ?int $userId = null, ?string $guestToken = null): bool
    {
        if ($id <= 0) {
            return false;
        }
        $this->ensureSchema();
        $params = ['id' => $id];
        $types = ['id' => ParameterType::INTEGER];
        $sql = 'SELECT 1 FROM chat_sessions WHERE id = :id' . $this->ownershipClause('', $userId, $guestToken, $params, $types);
        $found = $this->entityManager->getConnection()->fetchOne($sql, $params, $types);
        return $found !== false && $found !== null;
    }

    /** @return array<string,mixed>|null */
    public function getSession(int $id, ?int $userId = null, ?string $guestToken = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->ensureSchema();
        $params = ['id' => $id];
        $types = ['id' => ParameterType::INTEGER];
        $sql = 'SELECT id, user_id, guest_token, title, is_archived, created_at, updated_at FROM chat_sessions WHERE id = :id'
            . $this->ownershipClause('', $userId, $guestToken, $params, $types);
        $row = $this->entityManager->getConnection()->fetchAssociative($sql, $params, $types);
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['user_id'] = isset($row['user_id']) ? (int) $row['user_id'] : null;
        $row['guest_token'] = isset($row['guest_token']) ? (string) $row['guest_token'] : null;
        $row['is_archived'] = !empty($row['is_archived']);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function listSessions(?int $userId = null, ?string $guestToken = null, bool $archived = false): array
    {
        $this->ensureSchema();
        $sql = 'SELECT s.id, s.user_id, s.guest_token, s.title, s.is_archived, s.created_at, s.updated_at,
                    (SELECT COUNT(*) FROM chat_messages m WHERE m.session_id = s.id) AS message_count
                FROM chat_sessions s';
        $params = ['archived' => $archived ? 1 : 0];
        $types = [];

        $where = 's.is_archived = :archived';
        if ($userId !== null) {
            // connecté : strictement par user_id
            $where .= ' AND s.user_id = :user_id';
            $params['user_id'] = $userId;
            $types['user_id'] = ParameterType::INTEGER;
        } elseif ($guestToken !== null && $guestToken !== '') {
            // invité : par guest_token (user_id NULL)
            $where .= ' AND s.guest_token = :guest_token AND s.user_id IS NULL';
            $params['guest_token'] = $guestToken;
        } else {
            $where = '1 = 0';
        }

        $sql .= ' WHERE ' . $where . ' ORDER BY s.updated_at DESC, s.id DESC';

        $rows = $this->entityManager->getConnection()->fetchAllAssociative($sql, $params, $types);

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['user_id'] = isset($r['user_id']) ? (int) $r['user_id'] : null;
            $r['guest_token'] = isset($r['guest_token']) ? (string) $r['guest_token'] : null;
            $r['is_archived'] = !empty($r['is_archived']);
            $r['message_count'] = (int) ($r['message_count'] ?? 0);
            return $r;
        }, $rows);
    }

    public function renameSession(int $id, string $title, ?int $userId = null, ?string $guestToken = null): bool
    {
        if ($id <= 0) {
            return false;
        }
        $this->ensureSchema();
        $params = ['title' => $title, 'id' => $id];
        $types = ['id' => ParameterType::INTEGER];
        $sql = 'UPDATE chat_sessions SET title = :title, updated_at = NOW() WHERE id = :id'
            . $this->ownershipClause('', $userId, $guestToken, $params, $types);
        $affected = $this->entityManager->getConnection()->executeStatement($sql, $params, $types);
        return $affected > 0;
    }

    /**
     * Met à jour `title` (trim, max 120) et/ou `is_archived` + `updated_at`.
     * Renvoie la session mise à jour (appartenant à l'utilisateur) ou null.
     */
    public function updateSession(int $id, ?string $title, ?bool $isArchived, ?int $userId, ?string $guestToken = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->ensureSchema();

        if (!$this->sessionExists($id, $userId, $guestToken)) {
            return null;
        }

        $set = ['updated_at = NOW()'];
        $params = ['id' => $id];
        $types = ['id' => ParameterType::INTEGER];

        if ($title !== null) {
            $t = trim($title);
            if ($t === '') {
                return null; // titre non vide requis
            }
            $t = mb_substr($t, 0, 120);
            $set[] = 'title = :title';
            $params['title'] = $t;
        }
        if ($isArchived !== null) {
            $set[] = 'is_archived = :is_archived';
            $params['is_archived'] = $isArchived ? 1 : 0;
        }

        $sql = 'UPDATE chat_sessions SET ' . implode(', ', $set) . ' WHERE id = :id'
            . $this->ownershipClause('', $userId, $guestToken, $params, $types);

        $this->entityManager->getConnection()->executeStatement($sql, $params, $types);

        return $this->getSession($id, $userId, $guestToken);
    }

    public function deleteSession(int $id, ?int $userId = null, ?string $guestToken = null): bool
    {
        if ($id <= 0) {
            return false;
        }
        $this->ensureSchema();
        $conn = $this->entityManager->getConnection();

        if (!$this->sessionExists($id, $userId, $guestToken)) {
            return false;
        }

        $conn->executeStatement('DELETE FROM chat_messages WHERE session_id = :id', ['id' => $id], ['id' => ParameterType::INTEGER]);
        $params = ['id' => $id];
        $types = ['id' => ParameterType::INTEGER];
        $sql = 'DELETE FROM chat_sessions WHERE id = :id' . $this->ownershipClause('', $userId, $guestToken, $params, $types);
        $affected = $conn->executeStatement($sql, $params, $types);
        return $affected > 0;
    }

    /**
     * Clause d'appartenance : user_id si connecté ; sinon guest_token + user_id IS NULL.
     * (alias '' ou 's'...)
     */
    private function ownershipClause(string $alias, ?int $userId, ?string $guestToken, array &$params, array &$types): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        if ($userId !== null) {
            $params['user_id'] = $userId;
            $types['user_id'] = ParameterType::INTEGER;
            return ' AND ' . $prefix . 'user_id = :user_id';
        }
        if ($guestToken !== null && $guestToken !== '') {
            $params['guest_token'] = $guestToken;
            return ' AND ' . $prefix . 'guest_token = :guest_token AND ' . $prefix . 'user_id IS NULL';
        }
        return ' AND 1 = 0';
    }

    /**
     * Importe une conversation en cours (ex. invité) dans une session
     * appartenant à l'utilisateur connecté. Messages user/assistant + sources.
     *
     * @param list<array{role?:string,content?:string,sources?:mixed,sources_json?:mixed}> $messages
     */
    public function importSession(int $userId, string $title, array $messages): int
    {
        $sessionId = $this->createSession($title, $userId, null);

        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $role = ($m['role'] ?? '') === self::ROLE_ASSISTANT ? self::ROLE_ASSISTANT : self::ROLE_USER;
            $content = $m['content'] ?? null;
            if (!is_string($content) || trim($content) === '') {
                continue;
            }
            $sources = null;
            if (isset($m['sources']) && is_array($m['sources'])) {
                $sources = $m['sources'];
            } elseif (isset($m['sources_json']) && is_array($m['sources_json'])) {
                $sources = $m['sources_json'];
            }
            $this->addMessage($sessionId, $role, $content, $sources);
        }

        return $sessionId;
    }

    /** Met à jour `updated_at`. */
    public function touchSession(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE chat_sessions SET updated_at = NOW(), is_archived = FALSE WHERE id = :id',
            ['id' => $id],
            ['id' => ParameterType::INTEGER]
        );
    }

    // =====================================================================
    // Messages
    // =====================================================================

    /**
     * @param array<int,array<string,mixed>>|null $sources
     */
    public function addMessage(int $sessionId, string $role, string $content, ?array $sources = null): int
    {
        $this->ensureSchema();

        if (!in_array($role, [self::ROLE_USER, self::ROLE_ASSISTANT], true)) {
            throw new \InvalidArgumentException('role doit être "user" ou "assistant".');
        }

        $sourcesJson = $sources === null ? null : json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($sourcesJson === false) {
            $sourcesJson = null;
        }

        $conn = $this->entityManager->getConnection();
        $id = $conn->fetchOne(
            'INSERT INTO chat_messages (session_id, role, content, sources_json, created_at)
             VALUES (:session_id, :role, :content, :sources_json, NOW()) RETURNING id',
            [
                'session_id' => $sessionId,
                'role' => $role,
                'content' => $content,
                'sources_json' => $sourcesJson,
            ],
            ['session_id' => ParameterType::INTEGER]
        );

        $this->touchSession($sessionId);

        return (int) $id;
    }

    /** @return list<array<string,mixed>> */
    public function getMessages(int $sessionId, ?int $userId = null, ?string $guestToken = null): array
    {
        if ($sessionId <= 0) {
            return [];
        }
        $this->ensureSchema();

        // isolation : la session doit appartenir à l'utilisateur (ou à l'invité)
        if (!$this->sessionExists($sessionId, $userId, $guestToken)) {
            return [];
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, session_id, role, content, sources_json, created_at
             FROM chat_messages WHERE session_id = :id ORDER BY id ASC',
            ['id' => $sessionId],
            ['id' => ParameterType::INTEGER]
        );

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['session_id'] = (int) $r['session_id'];
            $r['sources_json'] = self::decodeSources($r['sources_json'] ?? null);
            // alias pratique pour le front-end
            $r['sources'] = $r['sources_json'];
            return $r;
        }, $rows);
    }

    /**
     * Historique (role/content) pour le modèle, ordre chronologique.
     *
     * @return list<array{role:string, content:string}>
     */
    public function historyForModel(int $sessionId, ?int $userId = null, ?string $guestToken = null, int $limit = 40): array
    {
        $messages = $this->getMessages($sessionId, $userId, $guestToken);
        $out = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? null;
            $content = $m['content'] ?? null;
            if (!is_string($content) || trim($content) === '') {
                continue;
            }
            if ($role !== self::ROLE_USER && $role !== self::ROLE_ASSISTANT) {
                continue;
            }
            $out[] = ['role' => $role, 'content' => $content];
        }
        return array_slice($out, -$limit);
    }

    /** @return list<array<string,mixed>>|null */
    private static function decodeSources(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
