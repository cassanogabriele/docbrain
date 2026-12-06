<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la colonne "source_url" à document_chunks : URL d'origine de chaque
 * chunk (souvent l'URL de la page scrapée ou ingérée). Utilisée par
 * /api/rag/query pour renvoyer un "url" par source dans la réponse JSON.
 */
final class Version20261122120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add source_url column to document_chunks table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source_url TEXT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS source_url');
    }
}
