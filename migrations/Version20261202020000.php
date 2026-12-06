<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mode invité + compte optionnel : `chat_sessions.guest_token`.
 *
 *   guest_token VARCHAR(64) NULL (jeton visiteur anonyme UUID) ; user_id reste NULLABLE.
 *   index sur guest_token. user_id ON DELETE CASCADE inchangé.
 *   À la connexion/inscription : UPDATE chat_sessions SET user_id=:uid, guest_token=NULL
 *   WHERE guest_token=:token.
 */
final class Version20261202020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable chat_sessions.guest_token (guest mode) + index';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_sessions ADD COLUMN IF NOT EXISTS guest_token VARCHAR(64) NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_chat_sessions_guest_token ON chat_sessions (guest_token)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_chat_sessions_guest_token');
        $this->addSql('ALTER TABLE chat_sessions DROP COLUMN IF EXISTS guest_token');
    }
}
