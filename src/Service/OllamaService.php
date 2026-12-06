<?php

namespace App\Service;

class OllamaService
{
    private string $ollamaHost;
    private int $connectTimeout;
    private int $embeddingTimeout;
    private int $generateTimeout;

    public function __construct(
        ?string $ollamaHost = null,
        // Timeouts alignés sur le contrôleur (set_time_limit 180 s) afin
        // d'éviter les coupures prématurées lors des générations longues.
        int $connectTimeout = 10,
        int $embeddingTimeout = 120,
        int $generateTimeout = 180
    ) {
        $envHost = $_ENV['OLLAMA_HOST'] ?? $_SERVER['OLLAMA_HOST'] ?? getenv('OLLAMA_HOST') ?: null;
        $this->ollamaHost = rtrim($ollamaHost ?? $envHost ?? 'http://localhost:11434', '/');
        $this->connectTimeout = $connectTimeout;
        $this->embeddingTimeout = $embeddingTimeout;
        $this->generateTimeout = $generateTimeout;
    }

    public function getEmbedding(string $text): array
    {
        $payload = json_encode([
            'model' => $_ENV['OLLAMA_EMBED_MODEL'] ?? $_SERVER['OLLAMA_EMBED_MODEL'] ?? 'nomic-embed-text',
            'prompt' => $text,
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            throw new \RuntimeException('Erreur JSON lors de la préparation de la requête d\'embedding: ' . json_last_error_msg());
        }

        $response = $this->sendPostRequest('/api/embeddings', $payload, $this->embeddingTimeout);
        $embedding = $response['embedding'] ?? null;

        if (!is_array($embedding) || $embedding === []) {
            throw new \RuntimeException('Réponse Ollama invalide pour l\'embedding: champ "embedding" manquant ou vide. Réponse: ' . $this->stringifyForError($response));
        }

        return $embedding;
    }

    /**
     * Vérifie la disponibilité d'Ollama (GET /api/tags).
     */
    public function isAvailable(): bool
    {
        $ch = curl_init(rtrim($this->ollamaHost, '/') . '/api/tags');
        if ($ch === false) {
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);

        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $result !== false && $httpCode >= 200 && $httpCode < 300;
    }

    /** num_predict : suffisant pour du code complet, sous le timeout de 180 s (512). */
    public const NUM_PREDICT = 512;

    /** Température basse pour limiter les divagations (0.2). */
    public const TEMPERATURE = 0.2;

    /** top_p : nucleus sampling conservateur. */
    public const TOP_P = 0.9;

    /** top_k conservé (échantillonnage Ollama ; retrieval top_k = 3 chunks). */
    public const TOP_K = 3;

    public function generate(string $prompt, ?string $system = null): string
    {
        // Sans num_predict, Ollama génère jusqu'à la fin du texte (-1) ce qui
        // peut dépasser le timeout du serveur web (504). On borne la sortie.
        // Options de génération STRICTEMENT conservées + num_predict suffisant
        // pour du code complet sous le timeout de 180 s :
        //   num_predict=512, temperature=0.2, top_k=3, stream=false.
        // keep_alive=10m : garde le modèle en RAM entre deux messages.
        // Modèle : `docbrain-expert` (Modelfile dédié) si présent,
        // sinon FALLBACK automatique sur le modèle de base. OLLAMA_GENERATE_MODEL honoré.
        $model = $this->resolveGenerateModel();

        $body = [
            'model' => $model,
            'prompt' => $prompt,
            'stream' => false,
            'keep_alive' => '10m',
            'options' => [
                'num_predict' => self::NUM_PREDICT,
                'temperature' => self::TEMPERATURE,
                'top_p' => self::TOP_P,
                'top_k' => self::TOP_K,
            ],
        ];

        // `system` Ollama : surcharge le prompt système du modèle pour ce seul appel.
        if (is_string($system) && trim($system) !== '') {
            $body['system'] = $system;
        }

        $payload = json_encode($body, JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            throw new \RuntimeException('Erreur JSON lors de la préparation de la requête de génération: ' . json_last_error_msg());
        }

        $response = $this->sendPostRequest('/api/generate', $payload, $this->generateTimeout);
        $text = $response['response'] ?? null;

        if (!is_string($text) || trim($text) === '') {
            throw new \RuntimeException('Réponse Ollama invalide pour la génération: champ "response" manquant ou vide. Réponse: ' . $this->stringifyForError($response));
        }

        return $text;
    }

    /**
     * Chat multi-tours Ollama (/api/chat).
     *
     * @param array<int, array{role:string, content:string}> $messages historique + message courant
     *        (roles : user / assistant ; le rôle system est accepté).
     * @param string|null $system prompt système (surcharge celui du modèle pour cet appel).
     * @return string contenu du message assistant.
     */
    public function chat(array $messages, ?string $system = null): string
    {
        $model = $this->resolveGenerateModel();

        $payloadMessages = [];
        if (is_string($system) && trim($system) !== '') {
            $payloadMessages[] = ['role' => 'system', 'content' => $system];
        }

        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $role = $m['role'] ?? null;
            $content = $m['content'] ?? null;
            if (!is_string($role) || !is_string($content) || trim($content) === '') {
                continue;
            }
            if (!in_array($role, ['system', 'user', 'assistant'], true)) {
                $role = 'user';
            }
            $payloadMessages[] = ['role' => $role, 'content' => $content];
        }

        // Sécurité : on s'assure qu'au moins un message utilisateur existe.
        if (!$this->hasUserMessage($payloadMessages)) {
            throw new \InvalidArgumentException('Aucun message utilisateur à envoyer à Ollama.');
        }

        // Paramètres stables conservés : num_predict suffisant pour du code
        // complet sous timeout 180 s, temperature 0.2, top_k 3, stream=false,
        // keep_alive=10m pour garder le modèle en RAM entre deux messages.
        $payload = json_encode([
            'model' => $model,
            'messages' => $payloadMessages,
            'stream' => false,
            'keep_alive' => '10m',
            'options' => [
                'num_predict' => self::NUM_PREDICT,
                'temperature' => self::TEMPERATURE,
                'top_p' => self::TOP_P,
                'top_k' => self::TOP_K,
            ],
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            throw new \RuntimeException('Erreur JSON lors de la préparation de la requête chat: ' . json_last_error_msg());
        }

        $response = $this->sendPostRequest('/api/chat', $payload, $this->generateTimeout);

        // /api/chat renvoie { message: { role, content }, done, ... }
        $content = $response['message']['content'] ?? null;
        if (is_string($content) && trim($content) !== '') {
            return $content;
        }

        // Tolérance : certains builds renvoient `response`.
        $fallback = $response['response'] ?? null;
        if (is_string($fallback) && trim($fallback) !== '') {
            return $fallback;
        }

        throw new \RuntimeException('Réponse Ollama invalide pour le chat: message.content manquant ou vide. Réponse: ' . $this->stringifyForError($response));
    }

    /** @param array<int, array{role?:string}> $messages */
    private function hasUserMessage(array $messages): bool
    {
        foreach ($messages as $m) {
            if (($m['role'] ?? null) === 'user') {
                return true;
            }
        }
        return false;
    }

    /** Modèle de génération configuré (OLLAMA_GENERATE_MODEL ou `docbrain-expert`). */
    private function generateModel(): string
    {
        $env = $_ENV['OLLAMA_GENERATE_MODEL'] ?? $_SERVER['OLLAMA_GENERATE_MODEL'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return 'docbrain-expert';
    }

    /** Modèle de base de fallback (OLLAMA_GENERATE_FALLBACK_MODEL ou `llama3.2:1b`). */
    private function fallbackGenerateModel(): string
    {
        $env = $_ENV['OLLAMA_GENERATE_FALLBACK_MODEL'] ?? $_SERVER['OLLAMA_GENERATE_FALLBACK_MODEL'] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }

        return 'llama3.2:1b';
    }

    /**
     * Modèle effectif : modèle configuré si présent dans Ollama,
     * sinon fallback automatique sur le modèle de base (s'il existe),
     * sinon renvoie le modèle configuré (l'appel lèvera une erreur Ollama claire).
     */
    private function resolveGenerateModel(): string
    {
        $model = $this->generateModel();
        if ($this->modelExists($model)) {
            return $model;
        }

        $fallback = $this->fallbackGenerateModel();
        if ($model !== $fallback && $this->modelExists($fallback)) {
            return $fallback;
        }

        return $model;
    }

    /** Vérifie qu'un modèle existe dans Ollama (GET /api/tags). */
    public function modelExists(string $model): bool
    {
        $model = trim($model);
        if ($model === '') {
            return false;
        }

        $ch = curl_init(rtrim($this->ollamaHost, '/') . '/api/tags');
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $httpCode < 200 || $httpCode >= 300) {
            return false;
        }

        $decoded = json_decode((string) $result, true);
        $models = is_array($decoded) && isset($decoded['models']) && is_array($decoded['models']) ? $decoded['models'] : [];

        // Nom demandé (avec ou sans tag) vs entrées Ollama (name / model, avec tag).
        $wanted = explode(':', $model, 2)[0];
        $wantedTag = str_contains($model, ':') ? $model : $model . ':latest';

        foreach ($models as $m) {
            if (!is_array($m)) {
                continue;
            }
            foreach (['name', 'model'] as $field) {
                $name = isset($m[$field]) && is_string($m[$field]) ? $m[$field] : '';
                if ($name === '') {
                    continue;
                }
                if ($name === $model || $name === $wantedTag) {
                    return true;
                }
                if (explode(':', $name, 2)[0] === $wanted) {
                    // tag explicite demandé => doit matcher ; sinon base match
                    if (!str_contains($model, ':') || $name === $wantedTag || $name === $model) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function sendPostRequest(string $endpoint, string $jsonPayload, int $timeout = 180): array
    {
        $url = $this->ollamaHost . $endpoint;
        $ch = curl_init($url);

        if ($ch === false) {
            throw new \RuntimeException('Impossible d\'initialiser cURL pour appeler Ollama: ' . $url);
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);

        $result = curl_exec($ch);
        $curlErrNo = curl_errno($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false) {
            $hint = $curlErrNo === CURLE_OPERATION_TIMEDOUT
                ? ' (timeout - Ollama met trop de temps à répondre ou est surchargé)'
                : ($curlErrNo === CURLE_COULDNT_CONNECT ? ' (connexion impossible - Ollama est-il démarré et accessible ?)' : '');
            throw new \RuntimeException(sprintf(
                'Erreur cURL vers Ollama [%s]: (%d) %s%s',
                $url,
                $curlErrNo,
                $curlError !== '' ? $curlError : 'erreur inconnue',
                $hint
            ));
        }

        $decoded = json_decode($result, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException(sprintf(
                'Réponse Ollama non-JSON (HTTP %d) depuis %s: %s. Corps: %s',
                $httpCode,
                $url,
                json_last_error_msg(),
                $this->truncate($result)
            ));
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = is_array($decoded) ? ($decoded['error'] ?? $decoded['message'] ?? null) : null;
            throw new \RuntimeException(sprintf(
                'Ollama a retourné HTTP %d depuis %s: %s. Corps: %s',
                $httpCode,
                $url,
                $message ?? 'erreur sans message',
                $this->truncate($result)
            ));
        }

        if (!is_array($decoded)) {
            throw new \RuntimeException('Réponse Ollama invalide (JSON non objet) depuis ' . $url . ': ' . $this->truncate($result));
        }

        return $decoded;
    }

    private function stringifyForError($value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return '[non sérialisable]';
        }
        return $this->truncate($json);
    }

    private function truncate(string $text, int $max = 500): string
    {
        $text = trim($text);
        if (strlen($text) <= $max) {
            return $text;
        }
        return substr($text, 0, $max) . '…';
    }
}