<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la colonne "source" attendue par l'entité DocumentChunk.
 * Sans cette colonne, chaque ingestion lève :
 *   SQLSTATE[42703]: column "source" of relation "document_chunks" does not exist
 * ce qui ferme l'EntityManager Doctrine et produit ensuite
 * "The EntityManager is closed." sur les appels suivants.
 */
final class Version20261117210500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add source column to document_chunks table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks ADD COLUMN IF NOT EXISTS source TEXT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_chunks DROP COLUMN IF EXISTS source');
    }
}
