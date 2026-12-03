<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Annonces : niveau de priorité fixé par la rédaction (announcement.priority).
 */
final class Version20261203090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Annonces : colonne priority (0 normale, 1 haute, 2 à la une) et index de tri.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE announcement ADD priority SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE INDEX idx_announcement_priority ON announcement (status, priority, starts_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_announcement_priority ON announcement');
        $this->addSql('ALTER TABLE announcement DROP priority');
    }
}
