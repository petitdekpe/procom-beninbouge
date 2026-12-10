<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Carrousels (séries d'images façon Instagram) : tables carousel et carousel_slide, et section d'accueil « carousel » insérée juste après « Récap ».";
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE carousel (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) NOT NULL, slug VARCHAR(280) NOT NULL, content LONGTEXT DEFAULT NULL, format VARCHAR(20) DEFAULT 'portrait' NOT NULL, meta_title VARCHAR(70) DEFAULT NULL, meta_description VARCHAR(200) DEFAULT NULL, status VARCHAR(20) NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, category_id INT DEFAULT NULL, author_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_1DD74700989D9B62 (slug), INDEX IDX_1DD7470012469DE2 (category_id), INDEX IDX_1DD74700F675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB");
        $this->addSql('CREATE TABLE carousel_slide (id INT AUTO_INCREMENT NOT NULL, image VARCHAR(255) NOT NULL, alt VARCHAR(255) DEFAULT NULL, sort_order INT DEFAULT 0 NOT NULL, carousel_id INT NOT NULL, INDEX IDX_BD7937A4C1CE5B98 (carousel_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE carousel ADD CONSTRAINT FK_1DD7470012469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE carousel ADD CONSTRAINT FK_1DD74700F675F31B FOREIGN KEY (author_id) REFERENCES author (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE carousel_slide ADD CONSTRAINT FK_BD7937A4C1CE5B98 FOREIGN KEY (carousel_id) REFERENCES carousel (id) ON DELETE CASCADE');

        // Place la section juste après « Récap » (sinon en fin de liste) en
        // décalant d'un cran les sections qui la suivent.
        $this->addSql("UPDATE home_section SET position = position + 1 WHERE position > COALESCE((SELECT p FROM (SELECT MIN(position) AS p FROM home_section WHERE type = 'recap') AS r), 2147483647) AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM home_section WHERE type = 'carousel') AS c)");
        $this->addSql("INSERT INTO home_section (type, position, enabled, category_id) SELECT 'carousel', COALESCE((SELECT MIN(position) + 1 FROM home_section WHERE type = 'recap'), (SELECT COALESCE(MAX(position), -1) + 1 FROM home_section)), 1, NULL FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM home_section WHERE type = 'carousel')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM home_section WHERE type = 'carousel'");
        $this->addSql('ALTER TABLE carousel_slide DROP FOREIGN KEY FK_BD7937A4C1CE5B98');
        $this->addSql('ALTER TABLE carousel DROP FOREIGN KEY FK_1DD7470012469DE2');
        $this->addSql('ALTER TABLE carousel DROP FOREIGN KEY FK_1DD74700F675F31B');
        $this->addSql('DROP TABLE carousel_slide');
        $this->addSql('DROP TABLE carousel');
    }
}
