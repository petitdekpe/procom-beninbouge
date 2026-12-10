<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens redirigés : table redirect_link (adresse courte /liens/{slug} vers une destination, avec compteur de clics).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE redirect_link (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, slug VARCHAR(180) NOT NULL, target_url VARCHAR(500) NOT NULL, click_count INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_69CA1C81989D9B62 (slug), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE redirect_link');
    }
}
