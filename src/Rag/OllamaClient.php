<?php

namespace App\Rag;

class OllamaClient {
    private string $baseUrl;
    private string $embedModel;
    private string $chatModel;
    private int $connectTimeout;
    private int $embeddingTimeout;
    private int $generateTimeout;

    public function __construct(
        string $baseUrl = 'http://localhost:11434',
        string $embedModel = 'nomic-embed-text',
        string $chatModel = 'docbrain-expert'
    ) {
        $envHost = $_ENV['OLLAMA_HOST'] ?? $_SERVER['OLLAMA_HOST'] ?? getenv('OLLAMA_HOST') ?: null;
        $envEmbed = $_ENV['OLLAMA_EMBED_MODEL'] ?? $_SERVER['OLLAMA_EMBED_MODEL'] ?? getenv('OLLAMA_EMBED_MODEL') ?: null;
        $envGenerate = $_ENV['OLLAMA_GENERATE_MODEL'] ?? $_SERVER['OLLAMA_GENERATE_MODEL'] ?? getenv('OLLAMA_GENERATE_MODEL') ?: null;

        $this->baseUrl = rtrim(is_string($envHost) && $envHost !== '' ? $envHost : $baseUrl, '/');
        $this->embedModel = is_string($envEmbed) && $envEmbed !== '' ? $envEmbed : $embedModel;
        $this->chatModel = is_string($envGenerate) && $envGenerate !== '' ? $envGenerate : $chatModel;
        // Timeouts alignés avec App\Service\OllamaService et le contrôleur (180 s).
        $this->connectTimeout = 10;
        $this->embeddingTimeout = 120;
        $this->generateTimeout = 180;
    }

    public function getEmbedding(string $text): array {
        $payload = json_encode(['model' => $this->embedModel, 'prompt' => $text]);
        $response = $this->sendPost('/api/embeddings', $payload, $this->embeddingTimeout);
        
        if (!isset($response['embedding'])) {
            throw new \RuntimeException("Erreur lors de la génération de l'embedding par Ollama.");
        }
        
        return $response['embedding'];
    }

    public function generate(string $prompt): string {
        $payload = json_encode([
            // `docbrain-expert` (Modelfile) si présent, sinon fallback modèle de base.
            'model' => $this->resolveChatModel(),
            'prompt' => $prompt,
            'stream' => false,
            // keep_alive=10m : garde le modèle en RAM entre deux messages.
            'keep_alive' => '10m',
            // Options de génération : stables, cohérentes avec OllamaService.
            'options' => [
                'num_predict' => 512,
                'temperature' => 0.2,
                'top_p' => 0.9,
                // Limite Ollama top_k = 3 (échantillonnage) ; retrieval top_k = 3 chunks.
                'top_k' => 3,
            ],
        ]);
        $response = $this->sendPost('/api/generate', $payload, $this->generateTimeout);

        if (!isset($response['response'])) {
            throw new \RuntimeException("Erreur lors de la génération de la réponse par le LLM.");
        }

        return trim($response['response']);
    }

    /** Modèle de chat effectif : chatModel si présent, sinon fallback base. */
    private function resolveChatModel(): string {
        if ($this->modelExists($this->chatModel)) {
            return $this->chatModel;
        }
        $fallback = 'llama3.2:1b';
        if ($this->chatModel !== $fallback && $this->modelExists($fallback)) {
            return $fallback;
        }
        return $this->chatModel;
    }

    /** Vérifie qu'un modèle existe dans Ollama (GET /api/tags). */
    public function modelExists(string $model): bool {
        $model = trim($model);
        if ($model === '') return false;
        $ch = curl_init($this->baseUrl . '/api/tags');
        if ($ch === false) return false;
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>3, CURLOPT_CONNECTTIMEOUT=>2]);
        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($result === false || $httpCode < 200 || $httpCode >= 300) return false;
        $decoded = json_decode((string) $result, true);
        $models = is_array($decoded) && isset($decoded['models']) && is_array($decoded['models']) ? $decoded['models'] : [];
        $wanted = explode(':', $model, 2)[0];
        foreach ($models as $m) {
            if (!is_array($m)) continue;
            foreach (['name','model'] as $field) {
                $name = isset($m[$field]) && is_string($m[$field]) ? $m[$field] : '';
                if ($name === '') continue;
                if ($name === $model || explode(':', $name, 2)[0] === $wanted) return true;
            }
        }
        return false;
    }

    private function sendPost(string $endpoint, string $jsonPayload, int $timeout = 180): array {
        $ch = curl_init($this->baseUrl . $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$result) {
            throw new \RuntimeException("Échec de la communication avec Ollama (HTTP $httpCode).");
        }

        return json_decode($result, true);
    }
}
