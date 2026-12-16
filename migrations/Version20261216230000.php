<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Statistiques des one-pages : table one_page_view.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE one_page_view (id INT AUTO_INCREMENT NOT NULL, source VARCHAR(100) NOT NULL, visitor_id VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, one_page_id INT NOT NULL, INDEX idx_one_page_view_page (one_page_id, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE one_page_view ADD CONSTRAINT FK_1138B2BA6C5D7ECA FOREIGN KEY (one_page_id) REFERENCES one_page (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE one_page_view');
    }
}
