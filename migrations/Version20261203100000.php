<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Articles : jusqu'à deux catégories supplémentaires en plus de la catégorie
 * principale (article.category_id, inchangée et obligatoire), soit trois au
 * plus. Table de liaison article_extra_category.
 */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Articles : table article_extra_category (catégories supplémentaires, 3 catégories au plus avec la principale).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE article_extra_category (article_id INT NOT NULL, category_id INT NOT NULL, INDEX IDX_EEABCD1A7294869C (article_id), INDEX IDX_EEABCD1A12469DE2 (category_id), PRIMARY KEY (article_id, category_id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE article_extra_category ADD CONSTRAINT FK_EEABCD1A7294869C FOREIGN KEY (article_id) REFERENCES article (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE article_extra_category ADD CONSTRAINT FK_EEABCD1A12469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article_extra_category DROP FOREIGN KEY FK_EEABCD1A7294869C');
        $this->addSql('ALTER TABLE article_extra_category DROP FOREIGN KEY FK_EEABCD1A12469DE2');
        $this->addSql('DROP TABLE article_extra_category');
    }
}
