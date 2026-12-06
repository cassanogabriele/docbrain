<?php

namespace App\Rag;

class RagService {
    /** Seuil de similarité minimum (0-1) pour qu'un chunk pgvector soit pertinent. */
    private const MIN_SIMILARITY = 0.70;

    /** Nombre maximal de chunks remontés et envoyés à Ollama (top_k). */
    private const TOP_K = 3;

    /** Longueur maximale d'un extrait dans le prompt (caractères). */
    private const MAX_CHUNK_CHARS = 800;

    private OllamaClient $ollamaClient;
    private VectorRepository $vectorRepository;
    private DocumentChunker $chunker;

    public function __construct(
        OllamaClient $ollamaClient, 
        VectorRepository $vectorRepository, 
        DocumentChunker $chunker
    ) {
        $this->ollamaClient = $ollamaClient;
        $this->vectorRepository = $vectorRepository;
        $this->chunker = $chunker;
    }

    public function ingest(string $content, string $source): int {
        $chunks = $this->chunker->chunk($content);
        $insertedCount = 0;

        foreach ($chunks as $chunk) {
            $embedding = $this->ollamaClient->getEmbedding($chunk);
            $this->vectorRepository->saveDocument($chunk, $source, $embedding);
            $insertedCount++;
        }

        return $insertedCount;
    }

    public function query(string $userQuery): array {
        $queryEmbedding = $this->ollamaClient->getEmbedding($userQuery);

        // top_k = 3 : on ne récupère que les 3 meilleurs chunks pour borner le contexte Ollama.
        $chunks = $this->vectorRepository->findSimilar($queryEmbedding, self::TOP_K);

        // Seuil de similarité minimum (score 0-1) : sans chunk pertinent, on
        // refuse de générer et on indique que l'information n'est pas dans la base.
        $bestSimilarity = 0.0;
        foreach ($chunks as $chunk) {
            $bestSimilarity = max($bestSimilarity, (float) ($chunk['similarity'] ?? 0.0));
        }

        $relevant = array_values(array_filter(
            $chunks,
            fn (array $chunk): bool => (float) ($chunk['similarity'] ?? 0.0) >= self::MIN_SIMILARITY
        ));

        // On garde au maximum les 3 meilleurs chunks (peut être vide : mode hybride débug de code).
        $relevant = array_slice($relevant, 0, self::TOP_K);

        // Chaque chunk est tronqué à ~800 caractères max.
        $contextParts = [];
        foreach ($relevant as $i => $chunk) {
            $content = trim((string) ($chunk['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $contextParts[] = ($i + 1) . '. ' . mb_substr($content, 0, self::MAX_CHUNK_CHARS);
        }
        $context = $contextParts ? implode("\n\n", $contextParts) : 'Aucun contexte pertinent.';

        // Moteur hybride : RAG si contexte pertinent, sinon débug/code autorisé.
        // Ne bloque PLUS sur « L'information n'est pas présente dans la base DocBrain »
        // quand l'utilisateur colle du code, une erreur/stacktrace ou demande un debug.
        $prompt = sprintf(
            "Tu es un assistant technique expert en développement logiciel.\n" .
            "Réponds EN FRANÇAIS, style technique.\n" .
            "Si le contexte fourni contient des extraits pertinents, appuie-toi dessus et cite les noms exacts.\n" .
            "Si l'utilisateur fournit du code, une erreur ou une stacktrace, ou demande une correction/un refactoring, ANALYSE le code fourni même sans contexte DocBrain : identifie les bugs, explique la cause, propose le CORRECTIF COMPLET dans un bloc Markdown ```langage.\n" .
            "Reste strictement dans le domaine du développement logiciel.\n\n" .
            "Contexte:\n%s\n\nQuestion: %s",
            $context,
            $userQuery
        );

        $answer = $this->ollamaClient->generate($prompt);

        return [
            'answer' => $answer,
            'source' => $relevant[0]['source'] ?? ($chunks[0]['source'] ?? null),
            'similarity' => round($bestSimilarity, 4)
        ];
    }
}
