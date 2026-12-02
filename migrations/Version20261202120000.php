<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conseil des ministres : case « Afficher la présentation sur le site »
 * (council_meeting.show_summary, cochée par défaut).
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conseil des ministres : colonne show_summary (afficher ou non la présentation).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_meeting ADD show_summary TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_meeting DROP show_summary');
    }
}
