<?php

namespace App\Controller\Api;

use App\Security\UserAuth;
use App\Service\ChatHistoryService;
use App\Service\ChatService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API conversationnelle multi-tours DocBrain.
 *
 * POST /api/chat
 * {
 *   "message": "…",                // ou "query" / "question"
 *   "history": [                     // échanges précédents (optionnel)
 *     {"role":"user","content":"…"},
 *     {"role":"assistant","content":"…"}
 *   ],
 *   "mode": "auto" | "rag" | "debug" | "code", // sélecteur : Auto / Explication (RAG) / Débogage / Génération de code
 *   "conversation_id": "…"           // optionnel, renvoyé tel quel
 * }
 *
 * Succès : { "success": true, "answer": "…", "sources": [...], ... }
 *   - sources : top_k = 3 chunks pgvector (similarité ≥ 0.70) quand pertinents.
 *   - NE bloque PAS sur « L'information n'est pas présente dans la base
 *     DocBrain » pour du code / une erreur / un debug : Ollama analyse et
 *     propose le correctif complet (reste dans le développement logiciel).
 * Paramètres stables conservés : num_predict (code complet < 180 s),
 *   temperature 0.2, top_k 3, stream=false, keep_alive=10m, timeouts 180 s.
 */
class ChatController extends AbstractController
{
    #[Route('/api/chat', name: 'api_chat', methods: ['POST'])]
    public function chat(Request $request, ChatService $chatService, ChatHistoryService $chatHistory, UserAuth $userAuth): JsonResponse
    {
        // Génération Ollama longue : autoriser jusqu'à 180 s d'exécution PHP.
        set_time_limit(180);

        try {
            $raw = $request->getContent();
            $data = json_decode($raw, true);

            // Tolérance : accepter aussi le formulaire classique.
            if (!is_array($data)) {
                $data = $request->request->all();
            }
            if (!is_array($data)) {
                $data = [];
            }

            if ($raw !== '' && $raw !== false && json_last_error() !== JSON_ERROR_NONE && !$request->request->all()) {
                return $this->json([
                    'success' => false,
                    'error' => 'JSON invalide dans la requête: ' . json_last_error_msg(),
                ], 400);
            }

            $message = $data['message'] ?? $data['query'] ?? $data['question'] ?? null;
            if (!is_string($message) || trim($message) === '') {
                return $this->json([
                    'success' => false,
                    'error' => 'Le champ "message" (ou "query"/"question") est obligatoire.',
                ], 400);
            }
            $message = trim($message);

            $history = $data['history'] ?? $data['messages'] ?? [];
            if (!is_array($history)) {
                $history = [];
            }

            $mode = $data['mode'] ?? ChatService::MODE_AUTO;
            if (!is_string($mode) || trim($mode) === '') {
                $mode = ChatService::MODE_AUTO;
            }

            // Utilisateur connecté RÉEL (id de `users`), jamais une valeur codée en dur.
            $user = $userAuth->currentUser();
            $userId = $user !== null ? (int) ($user['id'] ?? 0) : null;
            if ($userId !== null && $userId <= 0) { $userId = null; }

            // =============================================================
            // MODE INVITÉ (non connecté) : AUCUNE écriture PostgreSQL.
            // Multi-tours du tchat EN COURS transmis côté front-end
            // (derniers messages dans `history`). Pas de session en base.
            // =============================================================
            if ($userId === null) {
                $result = $chatService->chat($message, $history, $mode);

                return $this->json(array_merge([
                    'success' => true,
                    'session_id' => null,
                    'conversation_id' => null,
                    'is_new_session' => false,
                    'authenticated' => false,
                    'guest' => true,
                    'persisted' => false,            // rien écrit en base
                    'title' => null,
                    // alias pour compatibilité
                    'question' => $message,
                    'message' => $message,
                ], $result));
            }

            // =============================================================
            // UTILISATEUR CONNECTÉ : persistance PostgreSQL + historique DB.
            // =============================================================
            $chatHistory->ensureSchema();

            // id de session : session_id | conversation_id | conversationId (numérique)
            $sessionId = $this->parseSessionId(
                $data['session_id'] ?? $data['conversation_id'] ?? $data['conversationId'] ?? $data['chat_id'] ?? null
            );

            // Nouvelle discussion : 1er message => session rattachée à l'utilisateur,
            // titre = 50 premiers caractères de la question. Isolation par user_id.
            if ($sessionId === null || !$chatHistory->sessionExists($sessionId, $userId, null)) {
                $sessionId = $chatHistory->createSession($chatHistory->titleFromQuestion($message), $userId, null);
                $isNewSession = true;
            } else {
                $isNewSession = false;
            }

            // Historique multi-tours : source de vérité = base PostgreSQL
            // (session appartenant à l'utilisateur).
            $modelHistory = $chatHistory->historyForModel($sessionId, $userId, null);

            // Enregistre le message utilisateur AVANT génération.
            $chatHistory->addMessage($sessionId, ChatHistoryService::ROLE_USER, $message);

            $result = $chatService->chat($message, $modelHistory, $mode);

            // Enregistre la réponse assistant + ses sources JSON + updated_at.
            $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
            $chatHistory->addMessage($sessionId, ChatHistoryService::ROLE_ASSISTANT, (string) $result['answer'], $sources);

            return $this->json(array_merge([
                'success' => true,
                'session_id' => $sessionId,
                'conversation_id' => (string) $sessionId,
                'is_new_session' => $isNewSession,
                'authenticated' => true,
                'guest' => false,
                'persisted' => true,
                'title' => $chatHistory->getSession($sessionId, $userId, null)['title'] ?? null,
                // alias pour compatibilité
                'question' => $message,
                'message' => $message,
            ], $result));
        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            $stage = str_contains(strtolower($e->getMessage()), 'embedding') ? 'embedding'
                : (str_contains(strtolower($e->getMessage()), 'ollama') || str_contains(strtolower($e->getMessage()), 'curl') ? 'generation' : 'internal');

            // 502 pour un échec Ollama, 500 sinon ; jamais de blocage silencieux.
            $httpCode = $stage === 'internal' ? 500 : 502;

            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
                'details' => [
                    'stage' => $stage,
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                ],
            ], $httpCode);
        }
    }

    /** id de session numérique (string/int) ou null. */
    private function parseSessionId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || !ctype_digit($value)) {
                return null;
            }
            $n = (int) $value;
            return $n > 0 ? $n : null;
        }
        if (is_float($value)) {
            $n = (int) $value;
            return $n > 0 ? $n : null;
        }
        return null;
    }
}
