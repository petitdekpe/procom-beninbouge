<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Accueil : la section « Articles populaires » (les plus lus) est retirée du
 * site ; sa ligne disparaît de la liste des sections de /admin/home-sections.
 */
final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Accueil : suppression de la section « Articles populaires ».';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM home_section WHERE type = 'popular_articles'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("INSERT INTO home_section (type, position, enabled) SELECT 'popular_articles', COALESCE(MAX(position), -1) + 1, 0 FROM home_section");
    }
}
