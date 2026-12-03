<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Annonces : priorité d'affichage en carte et en pop-up, fixée par la rédaction.
 */
final class Version20261203090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Annonces : colonnes priority_card et priority_popup (priorité d\'affichage en carte et en pop-up).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE announcement ADD priority_card TINYINT(1) DEFAULT 0 NOT NULL, ADD priority_popup TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE announcement DROP priority_card, DROP priority_popup');
    }
}
