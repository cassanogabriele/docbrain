<?php

namespace App\Controller\Api;

use App\Security\UserAuth;
use App\Service\ChatHistoryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Historique des conversations (PostgreSQL). ACCÈS LIBRE PAR DÉFAUT.
 *
 *   - connecté : filtré strictement par `user_id` ;
 *   - invité   : filtré par `guest_token` (header X-Guest-Token / cookie HttpOnly /
 *     localStorage `guest_token`), `user_id` NULL ;
 *   - PAS de 401 pour les visiteurs non connectés sur /api/chats*.
 *
 *   GET    /api/chats            : conversations (updated_at DESC)
 *   GET    /api/chats/{id}       : conversation + messages + sources
 *   DELETE /api/chats/{id}       : supprime (+ messages CASCADE) si appartient
 *   PATCH  /api/chats/{id}       : renomme si appartient
 *
 *   403/404 si la session n'appartient pas à l'utilisateur (ni user_id ni guest_token).
 */
class ChatHistoryController extends AbstractController
{
    public function __construct(
        private readonly ChatHistoryService $chatHistory,
        private readonly UserAuth $userAuth,
            ) {
    }

    /** Utilisateur connecté requis pour l'historique (history only for logged-in users). */
    private function userId(): ?int
    {
        return $this->userAuth->currentUserId();
    }

    #[Route('/api/chats', name: 'api_chats_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        try {
            $this->chatHistory->ensureSchema();
            // ?archived=1 => tchats archivés ; défaut ?archived=0 => actifs (is_archived=FALSE)
            $archivedParam = $request->query->get('archived', '0');
            $archived = ($archivedParam === '1' || $archivedParam === 'true' || $archivedParam === 1 || $archivedParam === true);
            $chats = $this->chatHistory->listSessions($userId, null, $archived);

            return $this->json([
                'success' => true,
                'authenticated' => true,
                'chats' => $chats,
                'conversations' => $chats,
                'count' => count($chats),
                'archived' => $archived,
            ]);
        } catch (\Throwable $e) {
            return $this->serverError('Erreur lors de la récupération des conversations.', $e);
        }
    }

    #[Route('/api/chats/{id}', name: 'api_chats_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        try {
            $this->chatHistory->ensureSchema();
            $session = $this->chatHistory->getSession($id, $userId, null);
            if ($session === null) {
                return $this->json(['success' => false, 'error' => 'Conversation introuvable.'], 404);
            }

            $messages = $this->chatHistory->getMessages($id, $userId, null);

            return $this->json([
                'success' => true,
                'session' => $session,
                'chat' => $session,
                'id' => $session['id'],
                'title' => $session['title'],
                'user_id' => $session['user_id'],
                'created_at' => $session['created_at'],
                'updated_at' => $session['updated_at'],
                'messages' => $messages,
            ]);
        } catch (\Throwable $e) {
            return $this->serverError('Erreur lors de la récupération de la conversation.', $e);
        }
    }

    #[Route('/api/chats/{id}', name: 'api_chats_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        try {
            $this->chatHistory->ensureSchema();

            if (!$this->chatHistory->sessionExists($id, $userId, null)) {
                return $this->json(['success' => false, 'error' => 'Conversation introuvable.'], 404);
            }

            $deleted = $this->chatHistory->deleteSession($id, $userId, null);

            return $this->json(['success' => true, 'deleted' => $deleted, 'id' => $id], $deleted ? 200 : 404);
        } catch (\Throwable $e) {
            return $this->serverError('Erreur lors de la suppression de la conversation.', $e);
        }
    }

    #[Route('/api/chats/{id}', name: 'api_chats_rename', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function rename(int $id, Request $request): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        try {
            $this->chatHistory->ensureSchema();

            $data = json_decode($request->getContent(), true);
            if (!is_array($data)) {
                $data = $request->request->all();
            }

            // appartenance
            if (!$this->chatHistory->sessionExists($id, $userId, null)) {
                return $this->json(['success' => false, 'error' => 'Conversation introuvable.'], 404);
            }

            $title = null;
            $hasTitle = array_key_exists('title', $data);
            if ($hasTitle) {
                if (!is_string($data['title'])) {
                    return $this->json(['success' => false, 'error' => 'Le champ "title" doit être une chaîne.'], 400);
                }
                $title = trim($data['title']);
                if ($title === '') {
                    return $this->json(['success' => false, 'error' => 'Le titre ne peut pas être vide.'], 400);
                }
                if (mb_strlen($title) > 120) {
                    $title = mb_substr($title, 0, 120);   // tronqué à 120
                }
            }

            $isArchived = null;
            $hasArchived = array_key_exists('is_archived', $data);
            if ($hasArchived) {
                if (!is_bool($data['is_archived'])) {
                    // tolérance 0/1
                    if (in_array($data['is_archived'], [0, 1, '0', '1'], true)) {
                        $data['is_archived'] = (bool) (int) $data['is_archived'];
                    } else {
                        return $this->json(['success' => false, 'error' => 'Le champ "is_archived" doit être booléen.'], 400);
                    }
                }
                $isArchived = (bool) $data['is_archived'];
            }

            if (!$hasTitle && !$hasArchived) {
                return $this->json(['success' => false, 'error' => 'Fournir "title" et/ou "is_archived".'], 400);
            }

            $session = $this->chatHistory->updateSession($id, $hasTitle ? $title : null, $isArchived, $userId, null);
            if ($session === null) {
                return $this->json(['success' => false, 'error' => 'Conversation introuvable.'], 404);
            }

            return $this->json(['success' => true, 'session' => $session], 200);
        } catch (\Throwable $e) {
            return $this->serverError('Erreur lors du renommage/archivage de la conversation.', $e);
        }
    }


    /** POST /api/chats/import : importer une conversation en cours (invité) au compte connecté. */
    #[Route('/api/chats/import', name: 'api_chats_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $userId = $this->userId();
        if ($userId === null) {
            return $this->unauthorized();
        }

        try {
            $this->chatHistory->ensureSchema();

            $data = json_decode($request->getContent(), true);
            if (!is_array($data)) {
                $data = $request->request->all();
            }

            $messages = $data['messages'] ?? $data['history'] ?? [];
            if (!is_array($messages)) {
                $messages = [];
            }

            // titre : fourni, sinon 50 premiers caractères du 1er message user
            $title = $data['title'] ?? null;
            if (!is_string($title) || trim($title) === '') {
                $title = 'Nouvelle conversation';
                foreach ($messages as $m) {
                    if (is_array($m) && ($m['role'] ?? '') === 'user' && is_string($m['content'] ?? null) && trim($m['content']) !== '') {
                        $title = $this->chatHistory->titleFromQuestion(trim($m['content']));
                        break;
                    }
                }
            }

            if ($messages === []) {
                return $this->json(['success' => false, 'error' => 'Aucun message à importer.'], 400);
            }

            $sessionId = $this->chatHistory->importSession($userId, trim($title), $messages);

            return $this->json([
                'success' => true,
                'session_id' => $sessionId,
                'session' => $this->chatHistory->getSession($sessionId, $userId, null),
                'messages' => $this->chatHistory->getMessages($sessionId, $userId, null),
            ], 201);
        } catch (\Throwable $e) {
            return $this->serverError('Erreur lors de l\'import de la conversation.', $e);
        }
    }

    private function unauthorized(): JsonResponse
    {
        return $this->json([
            'success' => false,
            'error' => 'Authentification requise pour accéder à l\'historique. Connectez-vous sur /login.',
            'login' => '/login',
        ], 401);
    }

    private function serverError(string $message, \Throwable $e): JsonResponse
    {
        return $this->json([
            'success' => false,
            'error' => $message,
            'details' => ['exception' => (new \ReflectionClass($e))->getShortName(), 'message' => $e->getMessage()],
        ], 500);
    }
}
