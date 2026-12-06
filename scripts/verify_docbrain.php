#!/usr/bin/env php
<?php
/**
 * DocBrain — vérification CLI d'une recherche RÉELLE (RAG) sans serveur web.
 *
 * Réutilise App\Service\OllamaService (embedding nomic-embed-text +
 * génération `docbrain-expert` avec fallback `llama3.2:1b`, num_predict=450,
 * top_k=3, temperature=0.2, stream=false) + la même requête pgvector `<=>`
 * (top_k=3, seuil MIN_SIMILARITY=0.70) + même contrat de sources que /admin
 * et POST /api/rag/query.
 *
 * Usage :
 *   php scripts/verify_docbrain.php "Requêtes SQL pgvector"
 *   php scripts/verify_docbrain.php "Architecture Symfony"
 *   php scripts/verify_docbrain.php                 # les deux requêtes + fallback
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI uniquement.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
if (is_file($projectRoot . '/.env')) {
    (new \Symfony\Component\Dotenv\Dotenv())->bootEnv($projectRoot . '/.env');
}

use App\Service\OllamaService;

const TOP_K = 3;                 // top_k = 3 (retrieval) — conservé
const MIN_SIMILARITY = 0.70;     // seuil anti-hallucination — conservé
const MAX_CHUNK_CHARS = 800;     // extrait max dans le prompt — conservé
const NOT_IN_BASE = "L'information n'est pas présente dans la base DocBrain.";

$ollama = new OllamaService();

// Connexion base : DATABASE_URL sinon fallback pgvector natif (config/services.yaml).
$dsn = 'pgsql:host=127.0.0.1;port=5432;dbname=rag_db';
$user = 'rag_user';
$pass = 'rag_password';
$dbUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
if (is_string($dbUrl) && $dbUrl !== '') {
    $p = parse_url($dbUrl);
    if (is_array($p)) {
        $host = $p['host'] ?? '127.0.0.1';
        $port = (int) ($p['port'] ?? 5432);
        $name = ltrim((string) ($p['path'] ?? '/rag_db'), '/');
        $name = strtok($name, '?') ?: 'rag_db';
        $scheme = strtolower($p['scheme'] ?? 'pgsql');
        $driver = str_starts_with($scheme, 'postgres') || str_starts_with($scheme, 'pgsql') ? 'pgsql' : 'pgsql';
        $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $host, $port, $name);
        $user = isset($p['user']) ? rawurldecode($p['user']) : $user;
        $pass = isset($p['pass']) ? rawurldecode($p['pass']) : $pass;
    }
}

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function ask(OllamaService $ollama, PDO $pdo, string $question): void
{
    echo "============================================================\n";
    echo "QUESTION : $question\n";
    echo "------------------------------------------------------------\n";

    // embedding + recherche pgvector (cosinus <=>, top_k = 3)
    $qVec = $ollama->getEmbedding($question);
    $vector = '[' . implode(',', array_map(static fn ($v): string => (string) (0 + (float) $v), $qVec)) . ']';

    $stmt = $pdo->prepare(
        'SELECT id, content, source, source_url, embedding <=> CAST(:embedding AS vector) AS distance
         FROM document_chunks
         ORDER BY distance ASC
         LIMIT :limit'
    );
    $stmt->bindValue('embedding', $vector);
    $stmt->bindValue('limit', TOP_K, PDO::PARAM_INT);
    $stmt->execute();
    $chunks = $stmt->fetchAll();

    $sim = static fn (array $c): float => max(0.0, 1.0 - (float) ($c['distance'] ?? 1.0));
    $best = 0.0;
    foreach ($chunks as $c) { $best = max($best, $sim($c)); }
    $relevant = array_values(array_filter($chunks, static fn (array $c): bool => $sim($c) >= MIN_SIMILARITY));

    // Fallback strict
    if ($best < MIN_SIMILARITY || $relevant === []) {
        echo NOT_IN_BASE . "\n";
        echo "SOURCES : (aucune fiche correspondante ingérée — ajouter via /admin)\n\n";
        return;
    }

    // contexte (top_k=3, 800 caractères max/chunk)
    $contextParts = [];
    foreach (array_slice($relevant, 0, TOP_K) as $i => $c) {
        $content = trim((string) ($c['content'] ?? ''));
        if ($content === '') { continue; }
        $contextParts[] = ($i + 1) . '. ' . mb_substr($content, 0, MAX_CHUNK_CHARS);
    }
    $context = $contextParts ? implode("\n", $contextParts) : 'Aucun contexte pertinent.';

    $prompt = "Tu es une encyclopédie technique senior française. Réponds en français, strictement "
        . "à partir du contexte, sans inventer. Présente le code dans des blocs Markdown ```langage … ```. "
        . "Si rien n'est couvert, réponds : « " . NOT_IN_BASE . " ».\n\n"
        . "Contexte :\n$context\n\nQuestion : $question";

    try {
        $answer = $ollama->generate($prompt);
    } catch (\Throwable $e) {
        echo "Échec génération Ollama : " . $e->getMessage() . "\n\n";
        return;
    }

    $hasCode = str_contains($answer, '```');
    echo "RÉPONSE :\n$answer\n\n";
    echo 'BLOC DE CODE MARKDOWN : ' . ($hasCode ? 'OUI' : 'non (voir sources pour le code)') . "\n";

    echo "SOURCES (" . count(array_slice($relevant, 0, TOP_K)) . ") :\n";
    foreach (array_slice($relevant, 0, TOP_K) as $c) {
        $title = null;
        if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/m', (string) $c['content'], $m) === 1) { $title = trim($m[1]); }
        $src = isset($c['source']) && is_string($c['source']) && trim($c['source']) !== '' ? trim($c['source']) : null;
        $title ??= $src ?? 'Document DocBrain';
        $score = round($sim($c), 4);
        $excerpt = trim((string) preg_replace('/\s+/u', ' ', (string) $c['content']));
        $excerpt = mb_strlen($excerpt) > 160 ? rtrim(mb_substr($excerpt, 0, 159)) . '…' : $excerpt;
        printf("  - titre=%s | score=%.4f | source=%s\n    extrait=%s\n", $title, $score, $src ?? '(null)', $excerpt);
    }
    echo "\n";
}

$questions = [];
$argv = $_SERVER['argv'] ?? [];
array_shift($argv);
foreach ($argv as $a) { if (is_string($a) && trim($a) !== '') { $questions[] = trim($a); } }
if ($questions === []) { $questions = ['Requêtes SQL pgvector', 'Architecture Symfony']; }

foreach ($questions as $q) { ask($ollama, $pdo, $q); }

// Démonstration fallback
if (count($questions) === 2 && !isset($argv[0])) {
    ask($ollama, $pdo, 'zzqxxwv flibbertigibbet kwyjibo snizzblat');
}

exit(0);
