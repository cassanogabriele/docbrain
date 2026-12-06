<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la colonne "created_at" à document_chunks pour alimenter
 * l'endpoint GET /api/rag/stats (date d'ajout de chaque source).
 */
final class Version20261121120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add created_at column to document_chunks table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS created_at TIMESTAMPTZ DEFAULT NOW()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS created_at');
    }
}
