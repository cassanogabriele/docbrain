<?php

namespace App\Service;

use App\Rag\MarkdownChunker;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

class DocumentIngestionService
{
    private ManagerRegistry $managerRegistry;
    private OllamaService $ollamaService;

    public function __construct(ManagerRegistry $managerRegistry, OllamaService $ollamaService)
    {
        $this->managerRegistry = $managerRegistry;
        $this->ollamaService = $ollamaService;
    }

    /**
     * Retourne toujours un EntityManager ouvert.
     *
     * Si une opération ORM a déjà fermé le gestionnaire, on le remplace via
     * resetManager() plutôt que de réutiliser une instance inutilisable qui
     * provoquerait « The EntityManager is closed. ».
     */
    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->managerRegistry->getManager();

        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \RuntimeException('Le gestionnaire Doctrine par défaut n\'est pas un EntityManager ORM.');
        }

        if (!$entityManager->isOpen()) {
            $entityManager = $this->managerRegistry->resetManager();

            if (!$entityManager instanceof EntityManagerInterface || !$entityManager->isOpen()) {
                throw new \RuntimeException('Impossible de réinitialiser l\'EntityManager Doctrine fermé.');
            }
        }

        return $entityManager;
    }

    /**
     * Remplace le gestionnaire s'il a été fermé par une erreur ORM précédente.
     */
    private function resetManagerIfClosed(): void
    {
        $entityManager = $this->managerRegistry->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->managerRegistry->resetManager();
        }
    }

    /**
     * Ingère un document et retourne le nombre de chunks créés.
     *
     * @param string|null $source   clé stable de la source (URL, knowledge://…).
     * @param string|null $title    titre de la fiche (sinon déduit du Markdown).
     * @param string|null $category catégorie/langage (sinon détection automatique).
     */
    public function ingestText(
        string $text,
        ?string $source = null,
        ?string $title = null,
        ?string $category = null
    ): int {
        $text = trim($text);
        if ($text === '') {
            return 0;
        }

        // Métadonnées de la fiche, stockées sur chaque chunk.
        $title = $this->resolveTitle($text, $title, $source);
        $category = $this->resolveCategory($text, $category, $source);

        // Les embeddings sont générés une seule fois, avant toute écriture.
        $preparedChunks = $this->prepareChunks($text);

        if ($preparedChunks === []) {
            return 0;
        }

        // Insertion via DBAL (SQL direct) plutôt qu'avec l'ORM : une erreur SQL
        // ne ferme pas l'EntityManager, contrairement à un flush ORM en échec.
        $connection = $this->getEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            foreach ($preparedChunks as $index => $prepared) {
                $connection->executeStatement(
                    'INSERT INTO document_chunks (content, embedding, source, title, category, chunk_index, created_at)
                     VALUES (:content, :embedding, :source, :title, :category, :chunk_index, NOW())',
                    [
                        'content' => $prepared['content'],
                        'embedding' => '[' . implode(',', $prepared['embedding']) . ']',
                        'source' => $source,
                        'title' => $title,
                        'category' => $category,
                        'chunk_index' => $index,
                    ]
                );
            }

            $connection->commit();
        } catch (\Throwable $e) {
            // On annule toute la transaction pour ne pas laisser de chunks
            // partiellement insérés, puis on sécurise le gestionnaire.
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->resetManagerIfClosed();

            throw $e;
        }

        return count($preparedChunks);
    }

    /**
     * @return list<array{content: string, embedding: array}>
     */
    private function prepareChunks(string $text): array
    {
        // Chunking markdown-aware : sections + blocs de code atomiques (jamais
        // coupés dans un fence ```), cible 600–900 caractères avec chevauchement.
        // Même pipeline ensuite : embedding Ollama + insertion pgvector.
        $chunks = self::chunkMarkdown($text);
        $prepared = [];

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            $embedding = $this->ollamaService->getEmbedding($chunk);
            if (empty($embedding)) {
                continue;
            }

            $prepared[] = ['content' => $chunk, 'embedding' => $embedding];
        }

        return $prepared;
    }

    /**
     * Découpe un document Markdown/TXT/code en chunks de ~600–900 caractères.
     * Les fences ``` et ~~~ sont atomiques et ne sont jamais coupés.
     *
     * @return list<string>
     */
    public static function chunkMarkdown(
        string $markdown,
        int $maxChars = MarkdownChunker::DEFAULT_MAX_CHARS
    ): array {
        return MarkdownChunker::chunk($markdown, MarkdownChunker::DEFAULT_MIN_CHARS, $maxChars);
    }

    /** Titre de fiche : explicite, sinon premier titre Markdown, sinon source. */
    public static function extractTitle(string $text, ?string $fallback = null): ?string
    {
        return MarkdownChunker::extractTitle($text, $fallback);
    }

    /** Catégorie/langage : explicite, sinon détection par mots-clés. */
    public static function detectCategory(string $text, ?string $source = null): string
    {
        return MarkdownChunker::detectCategory($text, $source);
    }

    private function resolveTitle(string $text, ?string $title, ?string $source): string
    {
        $title = is_string($title) ? trim($title) : '';
        if ($title !== '') {
            return $title;
        }

        $fallback = $this->titleFromSource($source);
        $detected = MarkdownChunker::extractTitle($text, $fallback);

        return $detected ?? 'Document DocBrain';
    }

    private function resolveCategory(string $text, ?string $category, ?string $source): string
    {
        $category = is_string($category) ? trim($category) : '';
        if ($category !== '') {
            return $category;
        }

        return MarkdownChunker::detectCategory($text, $source);
    }

    private function titleFromSource(?string $source): ?string
    {
        if (!is_string($source) || trim($source) === '') {
            return null;
        }

        $source = trim($source);
        if (preg_match('#^https?://#i', $source) === 1) {
            $path = parse_url($source, PHP_URL_PATH);
            $base = is_string($path) ? basename($path) : '';
            return $base !== '' ? $base : $source;
        }

        $base = basename($source);
        $name = pathinfo($base, PATHINFO_FILENAME);

        return $name !== '' ? $name : $base;
    }
}
