<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pipeline RAG : métadonnées des chunks.
 *
 *   document_chunks.title       TEXT NULL          (titre de la fiche)
 *   document_chunks.category    VARCHAR(64) NULL   (PHP, Symfony, SQL, JS, Linux…)
 *   document_chunks.chunk_index INTEGER NOT NULL DEFAULT 0 (ordre dans la fiche)
 *
 * La colonne `embedding` reste `vector(768)` (nomic-embed-text).
 * Index ajoutés pour les suppressions/ré-ingestions par source et les filtres
 * par catégorie. La recherche vectorielle reste exacte (pas d'index ANN) afin
 * de garantir le top_k cosinus sur les petites collections DocBrain.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add document_chunks.title/category/chunk_index + indexes for the RAG pipeline';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS title TEXT NULL');
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS category VARCHAR(64) NULL');
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS chunk_index INTEGER NOT NULL DEFAULT 0');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_document_chunks_source ON document_chunks (source)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_document_chunks_category ON document_chunks (category)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_document_chunks_category');
        $this->addSql('DROP INDEX IF EXISTS idx_document_chunks_source');
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS chunk_index');
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS category');
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS title');
    }
}
