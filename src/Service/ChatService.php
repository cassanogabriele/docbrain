<?php

namespace App\Service;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moteur conversationnel multi-tours DocBrain.
 *
 * Hybride RAG + debug de code :
 *  - retrieval pgvector (top_k = 3, seuil de similarité 0.70) quand des fiches
 *    pertinentes existent dans `document_chunks` ; elles sont injectées dans le
 *    contexte et exposées en `sources` ;
 *  - NE bloque PLUS avec « L'information n'est pas présente dans la base
 *    DocBrain » quand l'utilisateur colle du code, une erreur/stacktrace ou
 *    demande un debug/refactoring : Ollama analyse le code, identifie les
 *    bugs, propose le correctif complet et explique la cause ;
 *  - historique de conversation multi-tours transmis au modèle ;
 *  - reste STRICTEMENT dans le domaine du développement logiciel.
 *
 * Paramètres stables conservés (adaptés au serveur) :
 *   num_predict suffisant pour du code complet sous timeout 180 s,
 *   temperature 0.2, top_k 3, stream=false, keep_alive=10m, timeouts 180 s.
 */
class ChatService
{
    public const MODE_AUTO = 'auto';
    public const MODE_RAG = 'rag';
    public const MODE_DEBUG = 'debug';
    public const MODE_CODE = 'code';

    /** Nombre de chunks pgvector remontés et injectés (top_k). */
    public const TOP_K = 3;

    /** Seuil de similarité minimum (0-1) pour qu'un chunk pgvector soit pertinent. */
    public const MIN_SIMILARITY = 0.70;

    /** Longueur maximale d'un extrait injecté dans le prompt (caractères). */
    public const MAX_CHUNK_CHARS = 800;

    /** Nombre maximal de messages d'historique conservés (≈ 10 derniers échanges). */
    public const MAX_HISTORY_MESSAGES = 20;

    /** Longueur maximale d'un message d'historique (caractères). */
    public const MAX_HISTORY_CHARS = 4000;

    /** Longueur maximale de la requête d'embedding (caractères). */
    private const MAX_RETRIEVAL_CHARS = 1800;

    public function __construct(
        private readonly OllamaService $ollamaService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<int, array<string,mixed>> $history messages précédents [{role, content}]
     * @return array<string,mixed>
     */
    public function chat(string $message, array $history = [], string $mode = self::MODE_AUTO): array
    {
        $message = trim($message);
        if ($message === '') {
            throw new \InvalidArgumentException('Le champ "message" (ou "query"/"question") est obligatoire.');
        }

        $mode = $this->normalizeMode($mode);
        $history = $this->sanitizeHistory($history);

        // Détection : code collé, erreur/stacktrace, demande debug/refactoring, question de programmation.
        $isCodeOrDebug = $this->detectCodeOrDebug($message, $mode);

        // ---- Retrieval pgvector (top_k=3, similarité >= 0.70) ----
        $retrievalQuery = $this->buildRetrievalQuery($message, $history);

        $relevantChunks = [];
        $retrievalError = null;
        try {
            $relevantChunks = $this->retrieveRelevantChunks($retrievalQuery);
        } catch (\Throwable $e) {
            // Ne bloque PAS la réponse pour une question de code/développement :
            // sans fiche pgvector on autorise Ollama à analyser le code. Pour le
            // reste, l'erreur de recherche vectorielle remonte (contrat inchangé).
            $retrievalError = $e->getMessage();
            if (!$isCodeOrDebug && $mode !== self::MODE_DEBUG) {
                throw $e;
            }
            $relevantChunks = [];
        }

        $sources = $this->buildSources($relevantChunks);
        $usedContext = $sources !== [];

        // ---- Assemblage du contexte injecté ----
        $context = $this->buildContext($relevantChunks);
        $userContent = '';
        if ($context !== null) {
            $userContent .= "CONTEXTE DOCBRAIN (extraits pgvector, top_k=" . self::TOP_K . ", similarité ≥ " . self::MIN_SIMILARITY . ") :\n" . $context . "\n\n";
        } else {
            $userContent .= "CONTEXTE DOCBRAIN : aucune fiche pertinente retrouvée (similarité < " . self::MIN_SIMILARITY . " ou base vide).\n\n";
        }
        $userContent .= "MESSAGE UTILISATEUR :\n" . $message;

        // ---- Messages multi-tours pour Ollama ----
        $messages = $history;
        $messages[] = ['role' => 'user', 'content' => $userContent];

        $answer = $this->ollamaService->chat($messages, $this->systemPrompt($mode));

        if (!is_string($answer) || trim($answer) === '') {
            throw new \RuntimeException('Réponse vide générée par Ollama.');
        }

        // Garantie de rendu IDE : si le modèle n'émet pas de bloc de code Markdown
        // mais qu'un chunk source en contient un, on ajoute le premier bloc
        // COMPLET verbatim depuis la source (aucune invention hors contexte).
        $answer = $this->ensureCodeBlock(trim($answer), $relevantChunks);

        return [
            'answer' => $answer,
            'sources' => $sources,
            'mode' => $mode,
            'mode_used' => $mode === self::MODE_AUTO ? ($isCodeOrDebug ? self::MODE_DEBUG : self::MODE_RAG) : $mode,
            'is_code_or_debug' => $isCodeOrDebug,
            'used_context' => $usedContext,
            'context_chunks' => count($relevantChunks),
            'retrieval_error' => $retrievalError,
        ];
    }

    // =====================================================================
    // Retrieval pgvector
    // =====================================================================

    /**
     * @return list<array<string,mixed>>
     */
    private function retrieveRelevantChunks(string $retrievalQuery): array
    {
        $embedding = $this->ollamaService->getEmbedding($retrievalQuery);
        if ($embedding === []) {
            return [];
        }

        $vectorString = '[' . implode(',', array_map(
            static fn ($v): float => is_numeric($v) ? (0 + $v) : 0.0,
            $embedding
        )) . ']';

        $conn = $this->entityManager->getConnection();

        // top_k = 3, distance cosinus pgvector (<=>), meilleurs voisins d'abord.
        // title/category/chunk_index sont les métadonnées de la fiche ingérée.
        // On ne retient que les chunks rattachés à une source gérée : les
        // résidus de crawl sans source (titre/catégorie vides) sont exclus.
        $rows = $conn->fetchAllAssociative(
            'SELECT id, content, source, source_url, title, category, chunk_index,
                    embedding <=> :embedding::vector AS distance
             FROM document_chunks
             WHERE embedding IS NOT NULL
               AND source IS NOT NULL
               AND TRIM(source) <> \'\'
             ORDER BY distance ASC
             LIMIT :limit',
            ['embedding' => $vectorString, 'limit' => self::TOP_K],
            ['limit' => ParameterType::INTEGER]
        );

        // Filtre seuil de similarité (score 0-1 = 1 - distance cosinus).
        return array_values(array_filter(
            $rows,
            fn (array $chunk): bool => $this->chunkSimilarity($chunk) >= self::MIN_SIMILARITY
        ));
    }

    private function chunkSimilarity(array $chunk): float
    {
        return max(0.0, 1.0 - (float) ($chunk['distance'] ?? 1.0));
    }

    // =====================================================================
    // Prompt
    // =====================================================================

    private function systemPrompt(string $mode): string
    {
        $common = <<<'PROMPT'
Tu es DocBrain, un assistant technique senior spécialisé UNIQUEMENT dans le développement logiciel.

RÈGLES OBLIGATOIRES (communes à tous les modes) :
- Réponds en français, de manière directe, technique et factuelle.
- Appuie-toi EN PRIORITÉ ABSOLUE sur les extraits « CONTEXTE DOCBRAIN » fournis (issus de pgvector). Cite les noms exacts (classes, fonctions, méthodes, fichiers, chemins, configs, paramètres, commandes) présents dans le contexte.
- N'invente JAMAIS de fonctions, classes, paramètres, fichiers ou comportements inexistants. Ne fabrique aucune source.
- Si le contexte ne contient pas la réponse et que la question porte sur un point précis absent de la base, indique-le clairement (« L'information n'est pas présente dans la base DocBrain ») AVANT de donner uniquement les fondamentaux certains, sans spéculation.
- Si l'utilisateur fournit du code ou une erreur, analyse le code/erreur fourni par l'utilisateur lui-même (c'est une donnée de la question), même sans fiche correspondante.
- Tiens compte de tout l'historique de conversation fourni (multi-tours).
- Reste STRICTEMENT dans le domaine du développement logiciel. Pour toute question hors domaine, refuse poliment et recentre.
- Utilise des blocs Markdown ```langage avec le langage exact quand du code est pertinent.
PROMPT;

        return match ($mode) {
            self::MODE_RAG => $common . <<<'PROMPT'


MODE EXPLICATION (encyclopédie / RAG) :
- Objectif : expliquer un concept technique de façon fiable.
- Structure ta réponse ainsi :
  1) Concept clé : définition précise et rôle.
  2) Cas d'usage concret : quand/pourquoi l'utiliser (contexte réel).
  3) Exemple court : exemple minimal fonctionnel (code si pertinent), basé sur le contexte DocBrain.
- Privilégie les extraits du contexte DocBrain. Si le contexte est insuffisant pour le point demandé, signale-le clairement puis donne uniquement les fondamentaux certains.
PROMPT,
            self::MODE_DEBUG => $common . <<<'PROMPT'


MODE DÉBOGAGE :
- Objectif : diagnostiquer et corriger un bug de façon minimale et sûre.
- Structure ta réponse ainsi :
  1) Cause probable : identifie le problème précis (symptôme -> origine).
  2) Pourquoi : explique le mécanisme qui provoque l'erreur.
  3) Correctif minimal prêt à copier : fournis le correctif le plus petit possible, complet et fonctionnel, dans un bloc ```langage.
- Base-toi sur le code/erreur fourni et sur le contexte DocBrain s'il est pertinent. N'invente pas d'API inexistante.
PROMPT,
            self::MODE_CODE => $common . <<<'PROMPT'


MODE GÉNÉRATION DE CODE :
- Objectif : produire une solution directement utilisable.
- Structure ta réponse ainsi :
  1) Code : fournis un code propre, complet, sécurisé et commenté, dans un bloc ```langage.
  2) Points critiques : brève explication des points importants (sécurité, limites, intégration).
- Respecte les noms/signatures existants du contexte DocBrain. Ne crée pas de fonctions ou paramètres inventés.
PROMPT,
            default => $common . <<<'PROMPT'


MODE AUTO :
- Détecte d'abord l'intention du message :
  - question théorique/concept -> réponds avec la structure Explication (Concept clé, Cas d'usage concret, Exemple court).
  - bug/erreur/stacktrace/comportement anormal -> réponds avec la structure Débogage (Cause probable, Pourquoi, Correctif minimal prêt à copier).
  - demande explicite de code/implémentation -> réponds avec la structure Génération de code (Code complet, Points critiques).
- Si l'intention est ambiguë, choisis la structure la plus utile et reste factuel.
PROMPT,
        };
    }

    private function buildContext(array $chunks): ?string
    {
        $parts = [];
        foreach ($chunks as $chunk) {
            $content = trim((string) ($chunk['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            // Titre + catégorie de la fiche pour contextualiser l'extrait.
            $title = isset($chunk['title']) ? trim((string) $chunk['title']) : '';
            $category = isset($chunk['category']) ? trim((string) $chunk['category']) : '';
            $label = '';
            if ($title !== '') {
                $label = $title;
                if ($category !== '') {
                    $label .= ' [' . $category . ']';
                }
                $label .= ' — ';
            } elseif ($category !== '') {
                $label = '[' . $category . '] ';
            }

            $parts[] = (count($parts) + 1) . '. ' . $label . mb_substr($content, 0, self::MAX_CHUNK_CHARS);
            if (count($parts) >= self::TOP_K) {
                break;
            }
        }

        return $parts === [] ? null : implode("\n\n", $parts);
    }

    private function buildRetrievalQuery(string $message, array $history): string
    {
        $query = trim($message);

        // Rebond multi-tours : pour un message court (« corrige la ligne 12 »…),
        // on enrichit la requête d'embedding avec le dernier échange.
        if ($history !== [] && mb_strlen($query) < 160) {
            $lastUser = null;
            $lastAssistant = null;
            foreach ($history as $m) {
                if ($m['role'] === 'user') {
                    $lastUser = $m['content'];
                } elseif ($m['role'] === 'assistant') {
                    $lastAssistant = $m['content'];
                }
            }
            $extra = '';
            if (is_string($lastUser)) {
                $extra .= "\n" . mb_substr($lastUser, 0, 800);
            }
            if (is_string($lastAssistant)) {
                $extra .= "\n" . mb_substr($lastAssistant, 0, 600);
            }
            $query .= $extra;
        }

        // Pour du gros code collé, on borne la requête d'embedding.
        return mb_substr(trim($query), 0, self::MAX_RETRIEVAL_CHARS);
    }

    // =====================================================================
    // Sources
    // =====================================================================

    /**
     * @param list<array<string,mixed>> $chunks
     * @return list<array<string,mixed>>
     */
    private function buildSources(array $chunks): array
    {
        $sources = [];
        $seen = [];
        foreach ($chunks as $chunk) {
            $distanceRaw = $chunk['distance'] ?? null;
            $distance = is_numeric($distanceRaw) ? (float) $distanceRaw : null;
            $content = (string) ($chunk['content'] ?? '');
            $source = isset($chunk['source']) && $chunk['source'] !== null ? (string) $chunk['source'] : null;
            $sourceUrl = isset($chunk['source_url']) && $chunk['source_url'] !== null ? (string) $chunk['source_url'] : null;
            $title = isset($chunk['title']) && $chunk['title'] !== null ? trim((string) $chunk['title']) : '';
            $category = isset($chunk['category']) && $chunk['category'] !== null ? trim((string) $chunk['category']) : '';

            // URL cliquable uniquement pour un vrai lien http(s).
            $url = null;
            foreach ([$sourceUrl, $source] as $candidate) {
                if (is_string($candidate) && preg_match('#^https?://#i', trim($candidate)) === 1) {
                    $url = trim($candidate);
                    break;
                }
            }

            $similarity = $distance !== null
                ? round(max(0.0, min(1.0, 1.0 - $distance)), 4)
                : round($this->chunkSimilarity($chunk), 4);

            $resolvedTitle = $this->resolveSourceTitle($title, $source, $sourceUrl, $content);

            // Une seule carte par fiche : les chunks sont ordonnés par similarité,
            // donc le premier rencontré est le meilleur extrait de la fiche.
            $dedupeKey = $source !== null && $source !== '' ? $source : $resolvedTitle;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $sources[] = [
                'id' => isset($chunk['id']) ? (int) $chunk['id'] : null,
                'title' => $resolvedTitle,
                'category' => $category !== '' ? $category : \App\Rag\MarkdownChunker::detectCategory($content, $source),
                'content' => $content,
                'excerpt' => $this->makeExcerpt($content, 280),
                'source' => $source,
                'source_url' => $sourceUrl,
                'url' => $url,
                'distance' => $distance,
                'similarity' => $similarity,
            ];
        }

        return $sources;
    }

    private function resolveSourceTitle(?string $title, ?string $source, ?string $sourceUrl, string $content): string
    {
        $title = is_string($title) ? trim($title) : '';
        if ($title !== '') {
            return $title;
        }

        $source = is_string($source) ? trim($source) : '';
        $sourceUrl = is_string($sourceUrl) ? trim($sourceUrl) : '';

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

        $firstLine = trim((string) preg_split('/\r\n|\r|\n/', trim($content))[0]);
        $firstLine = trim((string) preg_replace('/^#{1,6}\s+/', '', $firstLine));
        if ($firstLine !== '') {
            return mb_strlen($firstLine) > 80 ? rtrim(mb_substr($firstLine, 0, 79)) . '…' : $firstLine;
        }

        return 'Document DocBrain';
    }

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

    /**
     * Si la réponse ne contient aucun bloc de code Markdown alors qu'un chunk
     * pertinent en contient un, on ajoute le premier bloc COMPLET verbatim.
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
            if (preg_match('/```[\w+#.\/-]*[^\n]*\n[\s\S]*?\n?```/', $content, $m) === 1) {
                return rtrim($answer) . "\n\n" . $m[0];
            }
            if (preg_match('/```[\w+#.\/-]*[ \t]*\n[\s\S]*?```/', $content, $m) === 1) {
                return rtrim($answer) . "\n\n" . $m[0];
            }
        }

        return $answer;
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        // normalise séparateurs (« Debug / Code », « Encyclopédie RAG », « debug-code »…)
        $mode = (string) preg_replace('/\s*[\/\-]\s*/', '-', $mode);
        $mode = (string) preg_replace('/\s+/', '-', $mode);
        $mode = trim($mode, '-');

        if ($mode === self::MODE_DEBUG || str_contains($mode, 'debug') || str_contains($mode, 'debog')) {
            return self::MODE_DEBUG;
        }
        // "code" explicite (génération) ; le libellé historique "debug-code" est déjà capté par debug ci-dessus.
        if ($mode === self::MODE_CODE || $mode === 'generation-code' || $mode === 'code-generation' || $mode === 'gen-code') {
            return self::MODE_CODE;
        }
        if ($mode === self::MODE_RAG || str_contains($mode, 'rag') || str_contains($mode, 'encyclop') || str_contains($mode, 'explic')) {
            return self::MODE_RAG;
        }

        return self::MODE_AUTO;
    }

    /**
     * @param array<int, array<string,mixed>> $history
     * @return list<array{role:string, content:string}>
     */
    private function sanitizeHistory(array $history): array
    {
        $out = [];
        foreach ($history as $m) {
            if (!is_array($m)) {
                continue;
            }
            $role = $m['role'] ?? null;
            $content = $m['content'] ?? null;
            if (!is_string($content) || trim($content) === '') {
                continue;
            }
            if (!is_string($role) || !in_array($role, ['user', 'assistant'], true)) {
                continue; // on ignore les rôles "system" envoyés par le client
            }
            $out[] = ['role' => $role, 'content' => mb_substr(trim($content), 0, self::MAX_HISTORY_CHARS)];
        }

        // Garde les N derniers messages (≈ derniers échanges).
        return array_slice($out, -self::MAX_HISTORY_MESSAGES);
    }

    /** Détecte : code collé, erreur/stacktrace, demande debug/refactoring, question de programmation. */
    private function detectCodeOrDebug(string $message, string $mode): bool
    {
        if ($mode === self::MODE_DEBUG || $mode === self::MODE_CODE) {
            return true;
        }

        // code fence Markdown
        if (str_contains($message, '```')) {
            return true;
        }

        $m = mb_strtolower($message);

        $keywords = [
            'debug', 'débug', 'débog', 'bug', 'fix', 'corrige', 'correction', 'corriger',
            'erreur', 'error', 'exception', 'stacktrace', 'stack trace', 'traceback',
            'fatal error', 'warning:', 'notice:', 'deprecated', 'undefined', 'cannot ', "can't ",
            'sqlstate', 'syntax error', 'parse error', 'throw', 'catch', 'segfault', 'segmentation fault',
            'nullpointer', 'null pointer', 'refactor', 'refactoring', 'adapte', 'adapte-le', 'adapte le',
            'optimise', 'optimize', 'optimisation', 'rewrite', 'réécris', 'reécriture',
            'review', 'analyse ce', 'analyse le', 'analyse la', 'analyse mon', 'analyse ma',
            'explique pourquoi', 'pourquoi ça plante', 'pourquoi ca plante', 'why', 'explain',
            'ligne ', 'line ', 'code', 'snippet', 'requête sql', 'requete sql', 'query sql',
            'php', 'sql', 'javascript', 'typescript', 'symfony', 'react', 'python', 'laravel',
            'fonction', 'function', 'méthode', 'methode', 'classe', 'class ', 'namespace',
        ];

        foreach ($keywords as $k) {
            if (str_contains($m, $k)) {
                return true;
            }
        }

        // Tokens typiques de code.
        if (preg_match(
            '/(=>|->|::|\$[a-zA-Z_]|\{\s*$|\}\s*$|\bfunction\b|\bclass\b|\bdef\b|\bnamespace\b|\buse\s|\bimport\b|\breturn\b|\bSELECT\b|\bINSERT\b|\bUPDATE\b|\bDELETE\b|\bFROM\b|\bWHERE\b|\bpublic\b|\bprivate\b|\bprotected\b|<\?php)/i',
            $message
        ) === 1) {
            return true;
        }

        // Plusieurs lignes avec indentation => probable snippet.
        if (substr_count($message, "\n") >= 1 && preg_match('/^[ \t]{2,}\S/m', $message) === 1) {
            return true;
        }

        return false;
    }
}
