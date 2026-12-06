<?php

namespace App\Controller;

use App\Service\DocumentIngestionService;
use App\Service\OllamaService;
use App\Service\WebCrawlerService;
// (DBAL ParameterType non requis ici ; retrieval délégué à App\Service\ChatService.)
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/api/rag')]
class RagController extends AbstractController
{
    /** Nombre maximal de chunks remontés par la recherche vectorielle et envoyés à Ollama (top_k). */
    private const MAX_CONTEXT_CHUNKS = 3;

    /** Nombre maximal de chunks conservés dans le contexte Ollama (top_k = 3). */
    private const TOP_K = 3;

    /** Longueur maximale d'un extrait dans le prompt (caractères). */
    private const MAX_CHUNK_CHARS = 800;

    /** Seuil de similarité minimum (0-1) pour qu'un chunk pgvector soit pertinent. */
    private const MIN_SIMILARITY = 0.70;

    #[Route('/ingest', name: 'api_rag_ingest', methods: ['POST'])]
    public function ingest(Request $request, DocumentIngestionService $ingestionService): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }
        $text = $data['content'] ?? null;

        if (!$text) {
            return $this->json(['error' => 'Content is required'], 400);
        }

        // Métadonnées optionnelles de la fiche (sinon déduites du Markdown).
        $source = isset($data['source']) ? trim((string) $data['source']) : null;
        $title = isset($data['title']) ? trim((string) $data['title']) : null;
        $category = isset($data['category']) ? trim((string) $data['category']) : null;

        try {
            $chunksCount = $ingestionService->ingestText(
                (string) $text,
                $source !== '' ? $source : null,
                $title !== '' ? $title : null,
                $category !== '' ? $category : null
            );

            return $this->json([
                'status' => 'success',
                'message' => sprintf('%d chunks ingested successfully', $chunksCount),
                'chunks' => $chunksCount,
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }

    #[Route('/ingest-url', name: 'api_rag_ingest_url', methods: ['POST'])]
    public function ingestUrl(
        Request $request,
        \App\Service\WebPageScraper $scraper,
        DocumentIngestionService $ingestionService
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }
        $url = isset($data['url']) ? trim((string) $data['url']) : '';

        if ($url === '') {
            return $this->json(['error' => 'URL is required'], 400);
        }

        $title = isset($data['title']) ? trim((string) $data['title']) : null;
        $category = isset($data['category']) ? trim((string) $data['category']) : null;

        try {
            $result = $scraper->scrape($url);
            $text = $result['text'] ?? '';

            if ($text === '') {
                return $this->json([
                    'status' => 'success',
                    'message' => 'Aucun texte pertinent extrait, rien à ingérer.',
                    'url' => $url,
                    'chunks' => 0,
                ]);
            }

            $chunksCount = $ingestionService->ingestText(
                (string) $text,
                $url,
                $title !== '' ? $title : null,
                $category !== '' ? $category : null
            );

            return $this->json([
                'status' => 'success',
                'message' => sprintf('Page ingérée avec succès (%d chunks).', $chunksCount),
                'url' => $url,
                'chunks' => $chunksCount,
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }
    #[Route('/query', name: 'api_rag_query', methods: ['POST'])]
    public function query(
        Request $request,
        \App\Service\ChatService $chatService
    ): JsonResponse
    {
        // Génération Ollama longue : autoriser jusqu'à 180 s d'exécution PHP.
        set_time_limit(180);

        // Contrat de sortie cohérent :
        //  - succès  : { "success": true,  "question": ..., "answer": string, "sources": [ {id, content, source, distance}, ... ] }
        //  - échec   : { "success": false, "error": string, "details": { stage?, exception?, message?, ... } }
        //    avec un code HTTP pertinent : 400 entrée invalide, 502 échec Ollama, 500 erreur interne/pgvector.
        //
        // Moteur hybride multi-tours : RAG pgvector (top_k=3, similarité≥0.70) + débug de code.
        // NE bloque PLUS sur « L'information n'est pas présente dans la base DocBrain » quand
        // l'utilisateur colle du code, une erreur/stacktrace ou demande un debug/refactoring.
        // Paramètres optionnels : "history" (échanges précédents), "mode" (auto|rag|debug).
        try {
            $raw = $request->getContent();
            $data = json_decode($raw, true);
            if ($raw !== '' && $raw !== false && json_last_error() !== JSON_ERROR_NONE) {
                return $this->json([
                    'success' => false,
                    'error' => 'JSON invalide dans la requête: ' . json_last_error_msg(),
                    'details' => ['raw' => mb_substr((string) $raw, 0, 300)],
                ], 400);
            }
            if (!is_array($data)) {
                $data = [];
            }

            $question = $data['question'] ?? $data['query'] ?? $data['message'] ?? null;
            if (!is_string($question) || trim($question) === '') {
                return $this->json([
                    'success' => false,
                    'error' => 'Le champ "question" (ou "query"/"message") est obligatoire.',
                ], 400);
            }
            $question = trim($question);

            $history = $data['history'] ?? $data['messages'] ?? [];
            if (!is_array($history)) {
                $history = [];
            }
            $mode = isset($data['mode']) && is_string($data['mode']) ? $data['mode'] : \App\Service\ChatService::MODE_AUTO;

            $result = $chatService->chat($question, $history, $mode);

            return $this->json([
                'success' => true,
                'question' => $question,
                'answer' => $result['answer'],
                'sources' => $result['sources'],
                'mode' => $result['mode'],
                'mode_used' => $result['mode_used'],
                'is_code_or_debug' => $result['is_code_or_debug'],
                'used_context' => $result['used_context'],
                'context_chunks' => $result['context_chunks'],
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            // Distingue un échec Ollama (502) d'une erreur interne/pgvector (500).
            $isOllama = str_contains(strtolower($e->getMessage()), 'ollama')
                || str_contains(strtolower($e->getMessage()), 'curl')
                || str_contains(strtolower($e->getMessage()), 'embedding');

            return $this->json([
                'success' => false,
                'error' => 'Erreur lors du traitement de la requête.',
                'details' => [
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                    'message' => $e->getMessage(),
                    'file' => basename($e->getFile()) . ':' . $e->getLine(),
                ],
            ], $isOllama ? 502 : 500);
        }
    }


    #[Route('/sources', name: 'api_rag_sources_list', methods: ['GET'])]
    public function listSources(EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            $conn = $entityManager->getConnection();
            try {
                $rows = $conn->fetchAllAssociative(
                    "SELECT source, COUNT(*) AS chunks
                     FROM document_chunks
                     WHERE source IS NOT NULL AND TRIM(source) <> ''
                     GROUP BY source
                     ORDER BY source ASC"
                );
            } catch (\Throwable $inner) {
                // Compatibilité si la colonne "source" n'existe pas encore
                $rows = [];
            }

            $sources = array_map(static fn(array $row) => [
                'source' => (string) ($row['source'] ?? ''),
                'chunks' => (int) ($row['chunks'] ?? 0),
            ], $rows);

            return $this->json([
                'sources' => $sources,
                'count' => count($sources),
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Erreur lors de la récupération des sources.',
                'details' => [
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                    'message' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    #[Route('/sources', name: 'api_rag_sources_delete', methods: ['DELETE', 'POST'])]
    public function deleteSource(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            $payload = json_decode($request->getContent(), true);
            if (!is_array($payload)) {
                $payload = [];
            }

            $url = $request->query->get('url');
            if (!is_string($url) || trim($url) === '') {
                $url = $payload['url'] ?? $payload['source'] ?? null;
            }
            if (!is_string($url) || trim($url) === '') {
                return $this->json(['error' => 'Le champ "url" (ou "source") est obligatoire.'], 400);
            }
            $url = trim($url);

            $conn = $entityManager->getConnection();
            try {
                $deleted = $conn->executeStatement(
                    'DELETE FROM document_chunks WHERE source = :source',
                    ['source' => $url]
                );
            } catch (\Throwable $inner) {
                return $this->json([
                    'error' => 'Impossible de supprimer la source (colonne "source" absente ou erreur base de données).',
                    'details' => [
                        'exception' => (new \ReflectionClass($inner))->getShortName(),
                        'message' => $inner->getMessage(),
                    ],
                ], 500);
            }

            return $this->json([
                'status' => 'success',
                'url' => $url,
                'deleted' => (int) $deleted,
                'message' => sprintf('%d chunk(s) supprimé(s) pour cette source.', (int) $deleted),
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Erreur lors de la suppression de la source.',
                'details' => [
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                    'message' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    #[Route('/setup-db', name: 'api_setup_db')]
    public function setupDb(EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            $conn = $entityManager->getConnection();
            $conn->executeStatement('CREATE EXTENSION IF NOT EXISTS vector;');
            $conn->executeStatement('
                CREATE TABLE IF NOT EXISTS document_chunks (
                    id SERIAL PRIMARY KEY,
                    content TEXT NOT NULL,
                    embedding vector(768),
                    source TEXT NULL,
                    source_url TEXT NULL,
                    title TEXT NULL,
                    category VARCHAR(64) NULL,
                    chunk_index INTEGER NOT NULL DEFAULT 0,
                    created_at TIMESTAMPTZ DEFAULT NOW()
                );
            ');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source TEXT NULL;');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source_url TEXT NULL;');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS title TEXT NULL;');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS category VARCHAR(64) NULL;');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS chunk_index INTEGER NOT NULL DEFAULT 0;');
            $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ DEFAULT NOW();');
            $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_document_chunks_source ON document_chunks (source);');
            $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_document_chunks_category ON document_chunks (category);');

            return $this->json(['status' => 'Extension vector(768) et table document_chunks (source, title, category, chunk_index, created_at) prêtes.']);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Statistiques de la base : nombre total de chunks, nombre de sources
     * distinctes, et la liste détaillée de chaque source.
     */
    #[Route('/stats', name: 'api_rag_stats', methods: ['GET'])]
    public function stats(
        EntityManagerInterface $entityManager,
        OllamaService $ollamaService
    ): JsonResponse {
        try {
            $conn = $entityManager->getConnection();

            $totalChunks = (int) $conn->fetchOne('SELECT COUNT(*) FROM document_chunks');

            $rows = $conn->fetchAllAssociative(
                'SELECT source, COUNT(*) AS chunks, MIN(created_at) AS added_at
                 FROM document_chunks
                 WHERE source IS NOT NULL AND TRIM(source) <> \'\'
                 GROUP BY source
                 ORDER BY source ASC'
            );

            $sources = [];
            foreach ($rows as $row) {
                $url = trim((string) ($row['source'] ?? ''));
                if ($url === '') {
                    continue;
                }

                $domain = $this->extractDomain($url);
                $sources[] = [
                    'url' => $url,
                    'domain' => $domain,
                    'title' => $domain !== '' ? $domain : $url,
                    'chunks' => (int) ($row['chunks'] ?? 0),
                    'added_at' => $this->formatDateTime($row['added_at'] ?? null),
                ];
            }

            return $this->json([
                'success' => true,
                'total_chunks' => $totalChunks,
                'total_sources' => count($sources),
                'sources' => $sources,
                'status' => [
                    'pgvector' => true,
                    'ollama' => $ollamaService->isAvailable(),
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Erreur lors de la récupération des stats.',
                'details' => [
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                    'message' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    /**
     * Supprime tous les chunks associés à une source (URL).
     * Accepte l'URL via query string ou via le corps JSON (`url` ou `source`).
     */
    #[Route('/source', name: 'api_rag_source_delete', methods: ['DELETE'])]
    public function deleteSourceByUrl(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            $payload = json_decode($request->getContent(), true);

            $url = $request->query->get('url') ?? $request->query->get('source');
            if (!is_string($url) || trim($url) === '') {
                $url = is_array($payload) ? ($payload['url'] ?? $payload['source'] ?? null) : null;
            }

            if (!is_string($url) || trim($url) === '') {
                return $this->json(['error' => 'Le champ "url" est obligatoire.'], 400);
            }

            $url = trim($url);

            $deleted = $entityManager->getConnection()->executeStatement(
                'DELETE FROM document_chunks WHERE source = :source',
                ['source' => $url]
            );

            return $this->json([
                'success' => true,
                'status' => 'success',
                'url' => $url,
                'deleted' => (int) $deleted,
                'message' => sprintf('%d chunk(s) supprimé(s) pour cette source.', (int) $deleted),
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'error' => 'Erreur lors de la suppression de la source.',
                'details' => [
                    'exception' => (new \ReflectionClass($e))->getShortName(),
                    'message' => $e->getMessage(),
                ],
            ], 500);
        }
    }

    /**
     * Crawls une documentation entière : aspire la page de départ, extrait
     * les liens internes du même domaine/chemin de documentation et ingère
     * automatiquement chaque page unique dans la base vectorielle.
     *
     * Params : `url` (requis), `max_pages` (optionnel, défaut 5, max 15).
     */
    #[Route('/crawl', name: 'api_rag_crawl', methods: ['POST'])]
    public function crawl(Request $request, WebCrawlerService $crawler): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }

        $url = isset($data['url']) ? trim((string) $data['url']) : '';
        if ($url === '') {
            return $this->json(['error' => 'Le champ "url" est obligatoire.'], 400);
        }

        if (!filter_var($url, \FILTER_VALIDATE_URL)) {
            return $this->json(['error' => sprintf('L\'URL "%s" n\'est pas valide.', $url)], 400);
        }

        $maxPages = isset($data['max_pages']) ? (int) $data['max_pages'] : 5;
        $maxPages = max(1, min(15, $maxPages));

        $jobId = isset($data['job_id']) ? trim((string) $data['job_id']) : '';
        if ($jobId === '') {
            $jobId = bin2hex(random_bytes(8));
        }

        try {
            $result = $crawler->crawl($url, $maxPages, $jobId);

            return $this->json(array_merge(['success' => true], $result));
        } catch (\Throwable $e) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Progression d'un crawl en cours (GET /api/rag/crawl-status?job_id=...).
     */
    #[Route('/crawl-status', name: 'api_rag_crawl_status', methods: ['GET'])]
    public function crawlStatus(Request $request, WebCrawlerService $crawler): JsonResponse
    {
        $jobId = $request->query->get('job_id');
        if (!is_string($jobId) || trim($jobId) === '') {
            return $this->json(['success' => false, 'error' => 'Le paramètre "job_id" est obligatoire.'], 400);
        }

        $progress = $crawler->readProgress(trim($jobId));
        if ($progress === null) {
            return $this->json(['success' => false, 'status' => 'unknown', 'error' => 'Job introuvable.'], 404);
        }

        return $this->json(array_merge(['success' => true], $progress));
    }

    /**
     * Similarité (0-1) d'un chunk du jeu de résultats vectoriel :
     * score pgvector `1 - distance` (distance cosinus : 0 = identique, 2 = opposé).
     */
    private function chunkSimilarity(array $chunk): float
    {
        return max(0.0, 1.0 - (float) ($chunk['distance'] ?? 1.0));
    }

    /** Meilleur score de similarité (0-1) d'un jeu de chunks vectoriels. */
    private function bestSimilarity(array $chunks): float
    {
        $best = 0.0;
        foreach ($chunks as $chunk) {
            if (is_array($chunk)) {
                $best = max($best, $this->chunkSimilarity($chunk));
            }
        }
        return $best;
    }

    /**
     * Si la réponse ne contient aucun bloc de code Markdown (```…```) alors
     * qu'un chunk pertinent en contient un, on ajoute le premier bloc de code
     * COMPLET du chunk, verbatim, en fin de réponse. Préserve le rendu IDE
     * (coloration + numéros de ligne) sans rien inventer hors contexte.
     *
     * @param list<array<string,mixed>> $chunks
     */
    private function ensureCodeBlock(string $answer, array $chunks): string
    {
        if (str_contains($answer, '```')) {
            return $answer;
        }

        foreach ($chunks as $chunk) {
            $content = (string) ($chunk['content'] ?? '');
            if ($content === '') {
                continue;
            }
            // premier bloc fence ```lang … ``` complet du chunk source
            if (preg_match('/```[\w+#.\/-]*[^\n]*\n[\s\S]*?\n?```/', $content, $m) === 1) {
                return rtrim($answer) . "\n\n" . $m[0];
            }
            // bloc fence sans retour à la ligne avant le contenu
            if (preg_match('/```[\w+#.\/-]*[ \t]*\n[\s\S]*?```/', $content, $m) === 1) {
                return rtrim($answer) . "\n\n" . $m[0];
            }
        }

        return $answer;
    }

    /**
     * Titre lisible de la fiche source, pour la section « Sources ».
     * Ordre : source non-URL (ex. « Architecture Symfony ») → domaine de l'URL
     * source_url/source → premier titre Markdown du contenu → fallback.
     */
    private function resolveSourceTitle(?string $source, ?string $sourceUrl, string $content): string
    {
        $source = is_string($source) ? trim($source) : '';
        $sourceUrl = is_string($sourceUrl) ? trim($sourceUrl) : '';

        // Premier titre Markdown (#, ##, …) présent dans le chunk : titre de fiche lisible.
        if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/m', $content, $m) === 1) {
            return trim($m[1]);
        }

        if ($source !== '' && preg_match('#^https?://#i', $source) !== 1) {
            return $source;
        }

        foreach ([$sourceUrl, $source] as $candidate) {
            if ($candidate !== '' && preg_match('#^https?://#i', $candidate) === 1) {
                $host = parse_url($candidate, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    return strtolower($host);
                }
            }
        }

        if ($source !== '') {
            return $source;
        }

        // Dernier recours : première ligne lisible du contenu, sinon fallback.
        $firstLine = trim((string) preg_split('/\r\n|\r|\n/', trim($content))[0]);
        $firstLine = trim((string) preg_replace('/^#{1,6}\s+/', '', $firstLine));
        if ($firstLine !== '') {
            return mb_strlen($firstLine) > 80 ? rtrim(mb_substr($firstLine, 0, 79)) . '…' : $firstLine;
        }

        return 'Document DocBrain';
    }

    /** Extrait pertinent lisible : formattage conservé, tronqué à $max caractères. */
    private function makeExcerpt(string $content, int $max = 280): string
    {
        $text = trim($content);
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }

    private function extractDomain(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }

        return strtolower((string) $parts['host']);
    }

    /**
     * Formate une valeur date (string/DateTimeInterface) en date ISO ATOM,
     * ou null si non disponible.
     */
    private function formatDateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return (new \DateTimeImmutable($value))->format(\DateTimeInterface::ATOM);
            } catch (\Throwable) {
                return $value;
            }
        }

        return null;
    }
}