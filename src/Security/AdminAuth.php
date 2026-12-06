<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Gestion des identifiants d'administration de DocBrain.
 *
 * Identifiants lus dans l'environnement : ADMIN_USER et ADMIN_PASSWORD
 * (comparaison en temps constant via hash_equals) ou, si ADMIN_PASSWORD_HASH
 * est défini, vérification via password_verify().
 */
class AdminAuth
{
    private const SESSION_KEY = '_docbrain_admin_authenticated';

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    private function getSession(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        return $request !== null && $request->hasSession() ? $request->getSession() : null;
    }

    public function isAuthenticated(): bool
    {
        $session = $this->getSession();

        return $session !== null && (bool) $session->get(self::SESSION_KEY);
    }

    public function verifyCredentials(string $user, string $password): bool
    {
        $expectedUser = $_ENV['ADMIN_USER'] ?? $_SERVER['ADMIN_USER'] ?? null;
        if (!is_string($expectedUser) || $expectedUser === '') {
            return false;
        }
        if (!hash_equals($expectedUser, $user)) {
            return false;
        }

        $hash = $_ENV['ADMIN_PASSWORD_HASH'] ?? $_SERVER['ADMIN_PASSWORD_HASH'] ?? null;
        if (is_string($hash) && $hash !== '') {
            return password_verify($password, $hash);
        }

        $expectedPassword = $_ENV['ADMIN_PASSWORD'] ?? $_SERVER['ADMIN_PASSWORD'] ?? '';
        return hash_equals((string) $expectedPassword, $password);
    }

    public function login(string $user, string $password): bool
    {
        if (!$this->verifyCredentials($user, $password)) {
            return false;
        }

        $session = $this->getSession();
        if ($session !== null) {
            $session->set(self::SESSION_KEY, true);
        }

        return true;
    }

    public function logout(): void
    {
        $session = $this->getSession();
        if ($session !== null) {
            $session->invalidate();
        }
    }
}
