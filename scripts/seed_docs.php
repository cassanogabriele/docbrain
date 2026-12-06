#!/usr/bin/env php
<?php
/**
 * DocBrain — Seed idempotent de l'encyclopédie (fiches techniques FR + code complet).
 *
 * Script CLI autonome (PHP 8.2+), pas besoin de booter Symfony :
 *   - lit des fiches Markdown dans docs/seed/*.md,
 *   - découpe en chunks propres (sections + blocs de code atomiques, jamais coupés),
 *   - génère les embeddings via Ollama (nomic-embed-text, 768 dimensions),
 *   - insère dans PostgreSQL + pgvector (table document_chunks).
 *
 * IDEMPOTENT : pour chaque fiche, les anciens chunks seed sont supprimés puis
 * ré-insérés dans une transaction. Relancer le script ne crée aucun doublon.
 *
 * Usage :
 *   php scripts/seed_docs.php                 # seed toutes les fiches docs/seed/*.md
 *   php scripts/seed_docs.php --dir=docs/seed # dossier source
 *   php scripts/seed_docs.php --dry-run       # affiche sans écrire en base
 *   php scripts/seed_docs.php --list          # liste les fiches détectées
 *
 * Environnement (lus dans l'environnement puis .env à la racine) :
 *   DATABASE_URL          postgresql://user:pass@127.0.0.1:5432/rag_db
 *   OLLAMA_HOST           http://localhost:11434
 *   OLLAMA_EMBED_MODEL    nomic-embed-text
 *   EMBEDDING_DIMENSIONS  768
 */

declare(strict_types=1);

const SEED_SOURCE_URL_PREFIX = 'docbrain-seed:';
const DEFAULT_EMBED_MODEL = 'nomic-embed-text';
const DEFAULT_OLLAMA_HOST = 'http://localhost:11434';
const DEFAULT_EMBEDDING_DIM = 768;
/** Taille cible d'un chunk (caractères), blocs de code gardés atomiques. */
const MAX_CHUNK_CHARS = 950;
/** Timeout cURL pour l'embedding Ollama (secondes). */
const EMBEDDING_TIMEOUT = 120;

/* ----------------------------------------------------------------------- *
 *  Bootstrap
 * ----------------------------------------------------------------------- */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script doit être exécuté en ligne de commande.\n");
    exit(1);
}

$projectRoot = dirname(__DIR__);

/** Parse un .env simple (KEY=VALUE, quotes optionnelles) sans écraser l'environnement. */
function loadDotEnv(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($key === '') {
            continue;
        }
        // Retirer les quotes englobantes.
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }
        // Ne pas écraser une variable déjà présente dans l'environnement.
        $existing = getenv($key);
        if ($existing === false || $existing === '') {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    if ($v === false || $v === '') {
        $v = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    }
    if ($v === null || $v === '' || !is_string($v)) {
        return $default;
    }
    return $v;
}

/** @return array{dsn: string, user: ?string, password: ?string} */
function resolveDatabase(string $projectRoot): array
{
    $url = env('DATABASE_URL');
    if (is_string($url) && $url !== '') {
        $parts = parse_url($url);
        if (is_array($parts) && isset($parts['scheme'])) {
            $scheme = strtolower($parts['scheme']);
            $driver = match (true) {
                str_starts_with($scheme, 'postgresql'), str_starts_with($scheme, 'postgres'), $scheme === 'pgsql' => 'pgsql',
                str_starts_with($scheme, 'mysql'), $scheme === 'mariadb' => 'mysql',
                default => 'pgsql',
            };
            $host = $parts['host'] ?? '127.0.0.1';
            $port = (int) ($parts['port'] ?? ($driver === 'mysql' ? 3306 : 5432));
            $db = isset($parts['path']) ? ltrim($parts['path'], '/') : 'rag_db';
            // Retirer les paramètres query (ex. ?serverVersion=16&charset=utf8) du nom de base.
            $db = strtok($db, '?') ?: 'rag_db';
            $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $host, $port, $db);
            $user = isset($parts['user']) ? rawurldecode($parts['user']) : null;
            $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : null;
            return ['dsn' => $dsn, 'user' => $user, 'password' => $pass];
        }
    }

    // Fallback aligné sur config/services.yaml (PDO pgvector natif).
    return [
        'dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=rag_db',
        'user' => 'rag_user',
        'password' => 'rag_password',
    ];
}

/* ----------------------------------------------------------------------- *
 *  Chunking Markdown (sections + code atomique)
 * ----------------------------------------------------------------------- */

/** @return list<string> */
function splitBlocks(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $blocks = [];
    $current = [];
    $inFence = false;

    foreach ($lines as $line) {
        $isFence = (bool) preg_match('/^\s*(```+|~~~+)/', $line);
        if ($isFence) {
            if (!$inFence) {
                if ($current !== []) {
                    $blocks[] = implode("\n", $current);
                    $current = [];
                }
                $inFence = true;
                $current[] = $line;
                continue;
            }
            $current[] = $line;
            $blocks[] = implode("\n", $current);
            $current = [];
            $inFence = false;
            continue;
        }
        if ($inFence) {
            $current[] = $line;
            continue;
        }
        if (trim($line) === '') {
            if ($current !== []) {
                $blocks[] = implode("\n", $current);
                $current = [];
            }
            continue;
        }
        $current[] = $line;
    }
    if ($current !== []) {
        $blocks[] = implode("\n", $current);
    }

    return $blocks;
}

/** @return list<string> */
function chunkMarkdown(string $markdown, int $maxChars = MAX_CHUNK_CHARS): array
{
    $markdown = trim((string) preg_replace('/\r\n|\r/', "\n", $markdown));
    if ($markdown === '') {
        return [];
    }

    // 1) Découper en sections sur les titres (#, ##, ###), sans casser les fences.
    $lines = explode("\n", $markdown);
    $sections = [];
    $current = [];
    $inFence = false;
    foreach ($lines as $line) {
        if ((bool) preg_match('/^\s*(```+|~~~+)/', $line)) {
            $inFence = !$inFence;
        }
        if (!$inFence && preg_match('/^#{1,3}\s+\S/', $line) && $current !== []) {
            $sections[] = implode("\n", $current);
            $current = [];
        }
        $current[] = $line;
    }
    if ($current !== []) {
        $sections[] = implode("\n", $current);
    }

    // 2) Empaqueter les blocs atomiques en chunks <= maxChars (jamais dans un code fence).
    $chunks = [];
    foreach ($sections as $section) {
        $blocks = splitBlocks($section);
        $chunk = '';
        foreach ($blocks as $block) {
            if ($chunk === '') {
                $chunk = $block;
                continue;
            }
            if (mb_strlen($chunk) + mb_strlen($block) + 2 <= $maxChars) {
                $chunk .= "\n\n" . $block;
            } else {
                $chunks[] = trim($chunk);
                $chunk = $block;
            }
        }
        if (trim($chunk) !== '') {
            $chunks[] = trim($chunk);
        }
    }

    // 3) Filtrer les chunks vides.
    $chunks = array_values(array_filter($chunks, static fn (string $c): bool => trim($c) !== ''));

    return $chunks;
}

/**
 * Catégorie/langage dominant d'une fiche (même logique que
 * App\Rag\MarkdownChunker::detectCategory, version CLI autonome).
 */
function detectCategorySeed(string $text, ?string $source = null): string
{
    $haystack = mb_strtolower(($source ?? '') . "\n" . $text);

    $checks = [
        'Symfony' => ['symfony', 'doctrine', 'querybuilder', 'entitymanager', 'repository', 'phpunit', 'twig'],
        'Laravel' => ['laravel', 'eloquent', 'artisan'],
        'SQL' => ['postgresql', 'pgvector', 'mysql', 'sqlstate', 'select ', 'insert ', 'update ', 'delete ', ' join ', 'doctrine dbal'],
        'PHP' => ['<?php', 'namespace ', 'public function', 'private function', 'protected function', ' php '],
        'JavaScript' => ['javascript', 'typescript', 'react', 'node.js', 'npm ', 'const ', 'let ', '=>', 'jsx'],
        'Linux' => ['linux', 'nginx', 'php-fpm', 'systemd', 'bash', 'ubuntu', 'debian', 'cloudpanel', 'ssh '],
        'CSS' => ['stylesheet', 'flexbox', 'grid-template', ' css ', 'scss'],
        'Python' => ['python', 'django', 'flask', 'pip install'],
    ];

    $scores = [];
    foreach ($checks as $category => $keywords) {
        $score = 0;
        foreach ($keywords as $keyword) {
            if ($keyword !== '' && str_contains($haystack, $keyword)) {
                $score++;
            }
        }
        if ($score > 0) {
            $scores[$category] = $score;
        }
    }

    if ($scores === []) {
        return 'Général';
    }

    arsort($scores);

    return (string) array_key_first($scores);
}

/* ----------------------------------------------------------------------- *
 *  Ollama embeddings
 * ----------------------------------------------------------------------- */

/** @return list<float> */
function ollamaEmbedding(string $text, string $host, string $model): array
{
    $payload = json_encode(['model' => $model, 'prompt' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        throw new RuntimeException('JSON encoding error: ' . json_last_error_msg());
    }

    $ch = curl_init(rtrim($host, '/') . '/api/embeddings');
    if ($ch === false) {
        throw new RuntimeException('Impossible d\'initialiser cURL.');
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => EMBEDDING_TIMEOUT,
    ]);
    $result = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($result === false) {
        throw new RuntimeException(sprintf('cURL Ollama erreur (%d): %s', $errno, $err));
    }
    if ($http < 200 || $http >= 300) {
        throw new RuntimeException(sprintf('Ollama HTTP %d: %s', $http, substr((string) $result, 0, 300)));
    }
    $decoded = json_decode((string) $result, true);
    if (!is_array($decoded) || !isset($decoded['embedding']) || !is_array($decoded['embedding']) || $decoded['embedding'] === []) {
        throw new RuntimeException('Réponse Ollama invalide (champ "embedding" manquant/vide): ' . substr((string) $result, 0, 300));
    }

    $vector = [];
    foreach ($decoded['embedding'] as $v) {
        $vector[] = is_numeric($v) ? (float) $v : 0.0;
    }

    return $vector;
}

/* ----------------------------------------------------------------------- *
 *  Arguments CLI
 * ----------------------------------------------------------------------- */

$opts = getopt('', ['dir::', 'dry-run', 'list', 'help', 'model::']);
$seedDir = $projectRoot . '/docs/seed';
if (isset($opts['dir']) && is_string($opts['dir']) && $opts['dir'] !== '') {
    $dir = $opts['dir'];
    $seedDir = ($dir[0] === '/') ? $dir : ($projectRoot . '/' . ltrim($dir, './'));
}
$dryRun = array_key_exists('dry-run', $opts);
$listOnly = array_key_exists('list', $opts);
$showHelp = array_key_exists('help', $opts);

if ($showHelp) {
    echo <<<TXT
    DocBrain — seed d'encyclopédie idempotent.

    Options :
      --dir=DOSSIER   Dossier des fiches Markdown (défaut: docs/seed)
      --model=MODELE  Modèle d'embedding Ollama (défaut: env OLLAMA_EMBED_MODEL ou nomic-embed-text)
      --dry-run       N'écrit rien en base (génère quand même les embeddings sauf --list)
      --list          Liste les fiches et chunks sans appeler Ollama ni la base
      --help          Affiche cette aide

    TXT;
    exit(0);
}

loadDotEnv($projectRoot . '/.env');

$ollamaHost = env('OLLAMA_HOST', DEFAULT_OLLAMA_HOST) ?? DEFAULT_OLLAMA_HOST;
$embedModel = $opts['model'] ?? env('OLLAMA_EMBED_MODEL', DEFAULT_EMBED_MODEL) ?? DEFAULT_EMBED_MODEL;
if (!is_string($embedModel) || $embedModel === '') {
    $embedModel = DEFAULT_EMBED_MODEL;
}
$embeddingDim = (int) (env('EMBEDDING_DIMENSIONS', (string) DEFAULT_EMBEDDING_DIM) ?? DEFAULT_EMBEDDING_DIM);
if ($embeddingDim <= 0) {
    $embeddingDim = DEFAULT_EMBEDDING_DIM;
}

/* ----------------------------------------------------------------------- *
 *  Lecture des fiches
 * ----------------------------------------------------------------------- */

if (!is_dir($seedDir)) {
    fwrite(STDERR, "Dossier introuvable : $seedDir\n");
    exit(1);
}

$files = glob($seedDir . '/*.md') ?: [];
sort($files, SORT_STRING);
if ($files === []) {
    fwrite(STDERR, "Aucune fiche .md trouvée dans $seedDir\n");
    exit(1);
}

/** @var list<array{path:string,slug:string,title:string,category:string,source_key:string,chunks:list<string>}> $fiches */
$fiches = [];
foreach ($files as $file) {
    $md = file_get_contents($file);
    if ($md === false) {
        fwrite(STDERR, "Lecture impossible : $file\n");
        continue;
    }
    $slug = pathinfo($file, PATHINFO_FILENAME);
    // Titre = premier titre Markdown "# ...", sinon nom de fichier.
    $title = $slug;
    if (preg_match('/^#\s+(.+)$/m', $md, $m)) {
        $title = trim($m[1]);
    }
    $chunks = chunkMarkdown($md);
    $fiches[] = [
        'path' => $file,
        'slug' => $slug,
        'title' => $title,
        'category' => detectCategorySeed($md, $slug),
        'source_key' => SEED_SOURCE_URL_PREFIX . $slug,
        'chunks' => $chunks,
    ];
}

if ($listOnly) {
    foreach ($fiches as $f) {
        printf("• %s\n    source  : %s\n    chunks  : %d\n    clé seed: %s\n", $f['title'], $f['source_key'], count($f['chunks']), $f['source_key']);
    }
    printf("\n%d fiche(s).\n", count($fiches));
    exit(0);
}

/* ----------------------------------------------------------------------- *
 *  Connexion base + schéma idempotent
 * ----------------------------------------------------------------------- */

$db = resolveDatabase($projectRoot);

try {
    $pdo = new PDO($db['dsn'], $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'Connexion base impossible: ' . $e->getMessage() . "\n");
    exit(1);
}

// Schéma idempotent (ne casse rien si déjà présent).
$pdo->exec('CREATE EXTENSION IF NOT EXISTS vector;');
$pdo->exec(sprintf(
    'CREATE TABLE IF NOT EXISTS document_chunks (
        id SERIAL PRIMARY KEY,
        content TEXT NOT NULL,
        embedding vector(%d),
        source TEXT NULL,
        source_url TEXT NULL,
        title TEXT NULL,
        category VARCHAR(64) NULL,
        chunk_index INTEGER NOT NULL DEFAULT 0,
        created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
    );',
    $embeddingDim
));
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source TEXT NULL;');
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source_url TEXT NULL;');
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS title TEXT NULL;');
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS category VARCHAR(64) NULL;');
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS chunk_index INTEGER NOT NULL DEFAULT 0;');
$pdo->exec('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ NOT NULL DEFAULT NOW();');

/* ----------------------------------------------------------------------- *
 *  Ingestion idempotente
 * ----------------------------------------------------------------------- */

$totalChunks = 0;
$totalFiches = 0;

foreach ($fiches as $fiche) {
    $chunks = $fiche['chunks'];
    if ($chunks === []) {
        printf("⚠  %s : aucun chunk, ignoré.\n", $fiche['title']);
        continue;
    }

    printf("→ %s (%d chunk(s)) …\n", $fiche['title'], count($chunks));

    // Générer tous les embeddings AVANT toute écriture (transaction propre).
    $prepared = [];
    foreach ($chunks as $i => $chunkContent) {
        $embedding = ollamaEmbedding($chunkContent, $ollamaHost, $embedModel);
        $vector = '[' . implode(',', array_map(
            static fn (float $v): string => rtrim(rtrim(sprintf('%.10F', $v), '0'), '.') ?: '0',
            $embedding
        )) . ']';
        $prepared[] = ['content' => $chunkContent, 'embedding' => $vector];
        printf("    chunk %d/%d embedded (%d dims)\n", $i + 1, count($chunks), count($embedding));
    }

    if ($dryRun) {
        printf("   [dry-run] %d chunk(s) prêts, aucune écriture.\n", count($prepared));
        $totalFiches++;
        continue;
    }

    $pdo->beginTransaction();
    try {
        // IDEMPOTENCE : supprimer les anciens chunks de cette fiche seed.
        $del = $pdo->prepare('DELETE FROM document_chunks WHERE source_url = :key');
        $del->execute(['key' => $fiche['source_key']]);

        $ins = $pdo->prepare(
            'INSERT INTO document_chunks (content, embedding, source, source_url, title, category, chunk_index, created_at)
             VALUES (:content, CAST(:embedding AS vector), :source, :source_url, :title, :category, :chunk_index, NOW())'
        );
        $chunkIndex = 0;
        foreach ($prepared as $p) {
            $ins->execute([
                'content' => $p['content'],
                'embedding' => $p['embedding'],
                'source' => $fiche['title'],
                'source_url' => $fiche['source_key'],
                'title' => $fiche['title'],
                'category' => $fiche['category'],
                'chunk_index' => $chunkIndex++,
            ]);
        }
        $pdo->commit();
        printf("   ✓ %d chunk(s) inséré(s) [source=%s, clé=%s]\n", count($prepared), $fiche['title'], $fiche['source_key']);
        $totalChunks += count($prepared);
        $totalFiches++;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, '   ✗ Erreur insertion pour ' . $fiche['title'] . ': ' . $e->getMessage() . "\n");
    }
}

if ($dryRun) {
    printf("\n[dry-run] %d fiche(s) traitée(s). Rien écrit.\n", $totalFiches);
    exit(0);
}

// Récapitulatif global.
$total = (int) $pdo->query('SELECT COUNT(*) FROM document_chunks')->fetchColumn();
printf("\n✅ Seed terminé : %d fiche(s), %d chunk(s) inséré(s). Total base : %d chunk(s).\n", $totalFiches, $totalChunks, $total);

// Sources seed présentes.
$seeded = $pdo->query("SELECT source, COUNT(*) c FROM document_chunks WHERE source_url LIKE 'docbrain-seed:%' GROUP BY source ORDER BY source")->fetchAll();
foreach ($seeded as $row) {
    printf("   - %s (%d)\n", (string) $row['source'], (int) $row['c']);
}

exit(0);
