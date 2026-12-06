<?php

namespace App\Security;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Authentification UTILISATEUR DocBrain (séparée de l'admin).
 *
 * Table `users` (id, username UNIQUE, email NULL UNIQUE, password_hash, created_at).
 * Session : id utilisateur en session. Mot de passe hashé (password_hash).
 */
class UserAuth
{
    private const SESSION_KEY = '_docbrain_user_id';
    public const TABLE = 'users';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    private function getSession(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        return $request !== null && $request->hasSession() ? $request->getSession() : null;
    }

    // -----------------------------------------------------------------
    // Schéma
    // -----------------------------------------------------------------

    public function ensureSchema(): void
    {
        $conn = $this->entityManager->getConnection();
        $conn->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    username TEXT NOT NULL UNIQUE,
    email TEXT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)
SQL);
        $conn->executeStatement("ALTER TABLE users ADD COLUMN IF NOT EXISTS roles TEXT NOT NULL DEFAULT '[\"ROLE_USER\"]'");
    }

    // -----------------------------------------------------------------
    // État session
    // -----------------------------------------------------------------

    public function isAuthenticated(): bool
    {
        return $this->currentUserId() !== null;
    }

    public function currentUserId(): ?int
    {
        $session = $this->getSession();
        if ($session === null) {
            return null;
        }
        $id = $session->get(self::SESSION_KEY);
        $n = null;
        if (is_int($id)) {
            $n = $id;
        } elseif (is_string($id) && ctype_digit($id)) {
            $n = (int) $id;
        }
        if ($n === null || $n <= 0) {
            return null;
        }
        // jamais d'id codé en dur / session périmée : l'utilisateur DOIT exister dans `users`.
        if (!$this->userIdExists($n)) {
            return null; // non connecté en pratique -> mode Invité (aucune écriture DB)
        }
        return $n;
    }

    /** L'utilisateur existe-t-il dans `users` ? */
    public function userIdExists(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $this->ensureSchema();
        $found = $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM users WHERE id = :id',
            ['id' => $id],
            ['id' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
        return $found !== false && $found !== null;
    }

    /** @return array<string,mixed>|null */
    public function currentUser(): ?array
    {
        $id = $this->currentUserId();
        if ($id === null) {
            return null;
        }
        return $this->findById($id);
    }

    // -----------------------------------------------------------------
    // Utilisateurs
    // -----------------------------------------------------------------

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->ensureSchema();
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT id, username, email, roles, created_at FROM users WHERE id = :id',
            ['id' => $id],
            ['id' => ParameterType::INTEGER]
        );
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['roles'] = $this->normalizeRoles($row['roles'] ?? null);
        return $row;
    }

    /** @return list<string> */
    public function normalizeRoles(mixed $raw): array
    {
        $roles = [];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $roles = $decoded;
            }
        } elseif (is_array($raw)) {
            $roles = $raw;
        }
        $roles = array_values(array_filter(array_map(static fn($r) => is_string($r) ? trim($r) : '', $roles), static fn($r) => $r !== ''));
        if (!in_array('ROLE_USER', $roles, true)) {
            $roles[] = 'ROLE_USER';
        }
        return array_values(array_unique($roles));
    }

    public function hasRole(?array $user, string $role): bool
    {
        if ($user === null) {
            return false;
        }
        $roles = $this->normalizeRoles($user['roles'] ?? null);
        return in_array($role, $roles, true);
    }

    /** @return array<string,mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $this->ensureSchema();
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT id, username, email, password_hash, created_at FROM users WHERE LOWER(username) = LOWER(:username)',
            ['username' => $username]
        );
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        return $row;
    }

    public function usernameExists(string $username): bool
    {
        $this->ensureSchema();
        $found = $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM users WHERE LOWER(username) = LOWER(:username)',
            ['username' => $username]
        );
        return $found !== false && $found !== null;
    }

    /**
     * Crée un utilisateur. Renvoie l'id, ou null si pseudo déjà pris / invalide.
     */
    public function register(string $username, string $password, ?string $email = null): ?int
    {
        $username = trim($username);
        if ($username === '' || strlen($username) > 100) {
            return null;
        }
        if ($password === '' || strlen($password) < 4) {
            return null;
        }
        if ($email !== null) {
            $email = trim($email);
            if ($email === '') {
                $email = null;
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }
        }

        $this->ensureSchema();
        if ($this->usernameExists($username)) {
            return null;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($hash === false) {
            return null;
        }

        try {
            $id = $this->entityManager->getConnection()->fetchOne(
                'INSERT INTO users (username, email, password_hash, created_at)
                 VALUES (:username, :email, :password_hash, NOW()) RETURNING id',
                ['username' => $username, 'email' => $email, 'password_hash' => $hash]
            );
        } catch (\Throwable) {
            return null; // contrainte UNIQUE, etc.
        }

        return is_numeric($id) ? (int) $id : null;
    }

    /** Vérifie identifiants + ouvre la session. */
    public function login(string $username, string $password): bool
    {
        $user = $this->findByUsername(trim($username));
        if ($user === null) {
            return false;
        }
        $hash = $user['password_hash'] ?? '';
        if (!is_string($hash) || $hash === '' || !password_verify($password, $hash)) {
            return false;
        }

        $session = $this->getSession();
        if ($session !== null) {
            $session->set(self::SESSION_KEY, (int) $user['id']);
        }

        return true;
    }

    public function logout(): void
    {
        $session = $this->getSession();
        if ($session !== null) {
            $session->remove(self::SESSION_KEY);
            // détruit la session utilisateur (admin séparé, géré par AdminAuth)
            $session->invalidate();
        }
    }
}
