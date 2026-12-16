<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One-pages en HTML et CSS gérées dans l\'admin, avec logo à côté du menu (deux places) : table one_page.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE one_page (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(120) NOT NULL, slug VARCHAR(160) NOT NULL, meta_description VARCHAR(200) DEFAULT NULL, html MEDIUMTEXT NOT NULL, css MEDIUMTEXT DEFAULT NULL, logo VARCHAR(255) DEFAULT NULL, logo_effect VARCHAR(20) NOT NULL, header_slot SMALLINT DEFAULT NULL, published TINYINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_6054F509989D9B62 (slug), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE one_page');
    }
}
