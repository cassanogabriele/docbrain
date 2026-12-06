<?php

namespace App\Security;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mode invité DocBrain (accès libre par défaut).
 *
 * Identifiant visiteur anonyme `guest_token` (UUID v4, <=64 car.) :
 *   - stocké côté navigateur : localStorage `guest_token`
 *   - cookie `guest_token` HttpOnly (posé par le serveur)
 *   - header `X-Guest-Token` (envoyé par le client)
 *
 * Sans connexion, l'historique est filtré par `guest_token`.
 * À la connexion/inscription, les sessions liées au `guest_token` sont
 * rattachées au `user_id` (guest_token => NULL) et l'historique est filtré
 * strictement par `user_id`.
 */
class GuestManager
{
    public const COOKIE_NAME = 'guest_token';
    public const HEADER_NAME = 'X-Guest-Token';
    public const LOCALSTORAGE_KEY = 'guest_token';
    public const MAX_LEN = 64;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /** Token déjà présent (header X-Guest-Token > cookie > corps JSON), sinon null. */
    public function tokenFromRequest(Request $request): ?string
    {
        // header X-Guest-Token
        $header = $request->headers->get(self::HEADER_NAME);
        if (is_string($header) && $this->isValidToken($header)) {
            return trim($header);
        }

        // cookie guest_token (HttpOnly)
        $cookie = $request->cookies->get(self::COOKIE_NAME);
        if (is_string($cookie) && $this->isValidToken($cookie)) {
            return trim($cookie);
        }

        // corps JSON/form `guest_token` (optionnel)
        $body = json_decode((string) $request->getContent(), true);
        if (is_array($body) && isset($body[self::COOKIE_NAME]) && is_string($body[self::COOKIE_NAME])
            && $this->isValidToken($body[self::COOKIE_NAME])) {
            return trim($body[self::COOKIE_NAME]);
        }
        if ($request->request->has(self::COOKIE_NAME)) {
            $v = $request->request->get(self::COOKIE_NAME);
            if (is_string($v) && $this->isValidToken($v)) {
                return trim($v);
            }
        }

        return null;
    }

    /** Token existant ou nouvel UUID v4. */
    public function resolveToken(Request $request): string
    {
        return $this->tokenFromRequest($request) ?? self::generateToken();
    }

    /** UUID v4. */
    public static function generateToken(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    public function isValidToken(string $token): bool
    {
        $token = trim($token);
        return $token !== '' && strlen($token) <= self::MAX_LEN
            && preg_match('/^[A-Za-z0-9\-_]+$/', $token) === 1;
    }

    /** Pose le cookie `guest_token` HttpOnly sur la réponse. */
    public function attachCookie(Response $response, string $token): void
    {
        $response->headers->setCookie(Cookie::create(
            self::COOKIE_NAME,
            $token,
            time() + 60 * 60 * 24 * 365,   // 1 an
            '/',
            null,
            false,   // secure : false pour localhost ; prod https => true
            true,    // HttpOnly
            false,
            Cookie::SAMESITE_LAX
        ));
    }

    /**
     * Rattache les sessions invité au compte utilisateur.
     * UPDATE chat_sessions SET user_id=:uid, guest_token=NULL WHERE guest_token=:token
     */
    public function linkToUser(Request $request, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $token = $this->tokenFromRequest($request);
        if ($token === null) {
            return 0;
        }

        $sql = 'UPDATE chat_sessions SET user_id = :uid, guest_token = NULL WHERE guest_token = :token';

        return (int) $this->entityManager->getConnection()->executeStatement(
            $sql,
            ['uid' => $userId, 'token' => $token],
            ['uid' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
    }
}
