<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\DocumentIngestionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * DocBrain — ingestion de masse idempotente d'un répertoire de connaissances.
 *
 * Réutilise EXACTEMENT le même pipeline que /admin :
 *   App\Service\DocumentIngestionService::ingestText()
 *     → chunking markdown-aware (sections + blocs de code atomiques)
 *     → embedding Ollama (nomic-embed-text, 768 dims) via App\Service\OllamaService
 *     → INSERT pgvector dans document_chunks (transaction).
 *
 * Idempotent / anti-doublons :
 *   - clé source stable `knowledge://<chemin-relatif>` ;
 *   - hash SHA-256 du contenu ; un fichier inchangé est SAUTÉ ;
 *   - si le fichier change : DELETE propre de ses anciens chunks puis ré-ingestion ;
 *   - journal `knowledge_ingestion_log` (source_key, content_hash, …).
 */
#[AsCommand(
    name: 'app:train-docbrain',
    description: 'Ingère un répertoire de connaissances (md/txt/php/sql/js/py/html/css…) dans pgvector, idempotent.'
)]
final class TrainDocbrainCommand extends Command
{
    /** Extensions acceptées par défaut. */
    private const DEFAULT_EXTENSIONS = [
        'md', 'markdown', 'txt', 'text',
        'php', 'phtml', 'sql', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx',
        'py', 'html', 'htm', 'css', 'scss', 'xml', 'json', 'yaml', 'yml',
    ];

    /** source_key interne. */
    private const SOURCE_SCHEME = 'knowledge://';

    public function __construct(
        private readonly DocumentIngestionService $ingestionService,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('directory', InputArgument::OPTIONAL, 'Répertoire à ingérer', 'knowledge')
            ->addOption('extensions', null, InputOption::VALUE_OPTIONAL, 'Extensions séparées par virgule', implode(',', self::DEFAULT_EXTENSIONS))
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Ré-ingérer même si le hash est inchangé')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'N\'écrit rien, affiche seulement')
            ->addOption('source-prefix', null, InputOption::VALUE_OPTIONAL, 'Préfixe source', 'knowledge');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dirArg = (string) $input->getArgument('directory');
        $directory = $this->resolveDirectory($dirArg);
        if ($directory === null) {
            $io->error(sprintf('Répertoire introuvable : %s', $dirArg));
            return Command::FAILURE;
        }

        $extensions = array_values(array_filter(array_map(
            static fn (string $e): string => strtolower(trim(ltrim($e, '.'))),
            explode(',', (string) $input->getOption('extensions'))
        )));
        if ($extensions === []) {
            $extensions = self::DEFAULT_EXTENSIONS;
        }

        $force = (bool) $input->getOption('force');
        $dryRun = (bool) $input->getOption('dry-run');
        $prefix = trim((string) $input->getOption('source-prefix'), '/');

        $conn = $this->entityManager->getConnection();
        if (!$dryRun) {
            $this->ensureSchema($conn);
        }

        // 1) collecter les fichiers
        $files = $this->collectFiles($directory, $extensions);
        sort($files, SORT_STRING);

        $io->title('DocBrain — ingestion de masse (même pipeline que /admin)');
        $io->writeln(sprintf('Répertoire : <info>%s</info>', $directory));
        $io->writeln(sprintf('Extensions : <info>%s</info>', implode(', ', $extensions)));
        $io->writeln(sprintf('Fichiers détectés : <info>%d</info>', count($files)));
        if ($dryRun) {
            $io->note('Mode dry-run : rien n\'est écrit.');
        }
        $io->newLine();

        if ($files === []) {
            $io->warning('Aucun fichier à ingérer.');
            return Command::SUCCESS;
        }

        $processed = 0;
        $skipped = 0;
        $totalChunks = 0;
        $totalVectors = 0;

        $total = count($files);
        foreach ($files as $i => $file) {
            $rel = $this->relativePath($directory, $file);
            $sourceKey = self::SOURCE_SCHEME . str_replace('\\', '/', $rel);
            $position = sprintf('[%d/%d]', $i + 1, $total);

            $content = @file_get_contents($file);
            if ($content === false) {
                $io->writeln(sprintf('%s <error>LECTURE IMPOSSIBLE</error> %s', $position, $rel));
                continue;
            }

            $normalized = $this->normalizeContent($content);
            if (trim($normalized) === '') {
                $io->writeln(sprintf('%s <comment>VIDE</comment> %s', $position, $rel));
                continue;
            }

            $hash = hash('sha256', $normalized);

            // Titre lisible de la fiche (1er titre Markdown sinon nom de fichier).
            $title = $this->extractTitle($normalized) ?? pathinfo($file, PATHINFO_FILENAME);
            // Catégorie/langage dominant détecté sur le contenu + le chemin.
            $category = DocumentIngestionService::detectCategory($normalized, $rel);

            // Anti-doublon : inchangé ?
            if (!$force && !$dryRun && $this->isUnchanged($conn, $sourceKey, $hash)) {
                $io->writeln(sprintf('%s <comment>SAUTÉ (inchangé)</comment> %s', $position, $rel));
                $skipped++;
                continue;
            }

            $io->write(sprintf('%s <info>%s</info> %s … ', $position, $rel, $title));

            // nombre de chunks prévu (même chunking que /admin)
            $plannedChunks = count(DocumentIngestionService::chunkMarkdown($normalized));
            $io->writeln(sprintf('<comment>%d chunk(s) prévu(s)</comment>', $plannedChunks));

            if ($dryRun) {
                $totalChunks += $plannedChunks;
                $processed++;
                continue;
            }

            // mise à jour propre si le fichier a changé
            $conn->executeStatement('DELETE FROM document_chunks WHERE source = :source', ['source' => $sourceKey]);

            try {
                $inserted = $this->ingestionService->ingestText($normalized, $sourceKey, $title, $category);
            } catch (\Throwable $e) {
                $io->writeln(sprintf('   <error>ÉCHEC</error> %s', $e->getMessage()));
                // rollback logique : on retire tout chunk partiel de cette source
                $conn->executeStatement('DELETE FROM document_chunks WHERE source = :source', ['source' => $sourceKey]);
                continue;
            }

            // renseigner source_url + titre lisible pour la source (rendu Sources),
            // sans rien retirer : on ajoute des métadonnées propres.
            $conn->executeStatement(
                'UPDATE document_chunks SET source_url = :key WHERE source = :key',
                ['key' => $sourceKey]
            );

            $this->recordLog($conn, $sourceKey, $hash, $title, $inserted, $file);

            $io->writeln(sprintf('   <info>OK</info> %d vecteur(s) enregistré(s) [source=%s]', $inserted, $sourceKey));
            $processed++;
            $totalChunks += $plannedChunks;
            $totalVectors += $inserted;
        }

        $io->newLine();
        $io->success(sprintf(
            '%d fichier(s) ingéré(s), %d sauté(s), %d chunk(s) généré(s), %d vecteur(s) enregistré(s).',
            $processed,
            $skipped,
            $totalChunks,
            $totalVectors
        ));

        if (!$dryRun) {
            $total = (int) $conn->fetchOne('SELECT COUNT(*) FROM document_chunks');
            $io->writeln(sprintf('Total pgvector document_chunks : <info>%d</info>', $total));
        }

        return Command::SUCCESS;
    }

    /** @param list<string> $extensions @return list<string> */
    private function collectFiles(string $directory, array $extensions): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $info */
        foreach ($it as $info) {
            if (!$info->isFile()) {
                continue;
            }
            $ext = strtolower($info->getExtension());
            if (in_array($ext, $extensions, true)) {
                $files[] = $info->getPathname();
            }
        }

        return $files;
    }

    private function resolveDirectory(string $dir): ?string
    {
        $candidates = [$dir];
        if (!str_starts_with($dir, '/')) {
            $candidates[] = rtrim($this->projectDir(), '/') . '/' . ltrim($dir, '/');
        }
        foreach ($candidates as $c) {
            if (is_dir($c)) {
                return rtrim($c, '/');
            }
        }
        return null;
    }

    private function projectDir(): string
    {
        // remonte jusqu'à la racine du projet (dossier contenant composer.json + src)
        $dir = dirname((new \ReflectionClass(\App\Kernel::class))->getFileName() ?: __DIR__);
        return dirname($dir);
    }

    private function relativePath(string $base, string $file): string
    {
        $base = rtrim(str_replace('\\', '/', $base), '/') . '/';
        $file = str_replace('\\', '/', $file);
        if (str_starts_with($file, $base)) {
            return substr($file, strlen($base));
        }
        return basename($file);
    }

    private function normalizeContent(string $content): string
    {
        // retirer BOM + normaliser retours chariot
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        return str_replace(["\r\n", "\r"], "\n", $content);
    }

    private function extractTitle(string $content): ?string
    {
        if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/m', $content, $m) === 1) {
            return trim($m[1]);
        }
        return null;
    }

    private function ensureSchema(Connection $conn): void
    {
        $conn->executeStatement('CREATE EXTENSION IF NOT EXISTS vector;');
        $conn->executeStatement(sprintf(
            'CREATE TABLE IF NOT EXISTS document_chunks (
                id SERIAL PRIMARY KEY,
                content TEXT NOT NULL,
                embedding vector(768),
                source TEXT NULL,
                source_url TEXT NULL,
                title TEXT NULL,
                category VARCHAR(64) NULL,
                chunk_index INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );'
        ));
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source TEXT NULL;');
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source_url TEXT NULL;');
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS title TEXT NULL;');
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS category VARCHAR(64) NULL;');
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS chunk_index INTEGER NOT NULL DEFAULT 0;');
        $conn->executeStatement('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ NOT NULL DEFAULT NOW();');
        $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_document_chunks_source ON document_chunks (source);');
        $conn->executeStatement('CREATE INDEX IF NOT EXISTS idx_document_chunks_category ON document_chunks (category);');

        $conn->executeStatement(
            'CREATE TABLE IF NOT EXISTS knowledge_ingestion_log (
                source_key TEXT PRIMARY KEY,
                content_hash TEXT NOT NULL,
                title TEXT NULL,
                chunks INTEGER NOT NULL DEFAULT 0,
                file_path TEXT NULL,
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );'
        );
    }

    private function isUnchanged(Connection $conn, string $sourceKey, string $hash): bool
    {
        $stored = $conn->fetchOne('SELECT content_hash FROM knowledge_ingestion_log WHERE source_key = :k', ['k' => $sourceKey]);
        return is_string($stored) && hash_equals($stored, $hash);
    }

    private function recordLog(Connection $conn, string $sourceKey, string $hash, string $title, int $chunks, string $file): void
    {
        $conn->executeStatement(
            'INSERT INTO knowledge_ingestion_log (source_key, content_hash, title, chunks, file_path, updated_at)
             VALUES (:k, :h, :t, :c, :f, NOW())
             ON CONFLICT (source_key) DO UPDATE SET
                content_hash = EXCLUDED.content_hash,
                title = EXCLUDED.title,
                chunks = EXCLUDED.chunks,
                file_path = EXCLUDED.file_path,
                updated_at = NOW()',
            ['k' => $sourceKey, 'h' => $hash, 't' => $title, 'c' => $chunks, 'f' => $file]
        );
    }
}
