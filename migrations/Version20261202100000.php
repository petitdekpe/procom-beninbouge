<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conseil des ministres : table council_meeting (date, présentation, compte
 * rendu = document de la documenthèque), rattachement optionnel des articles
 * (article.council_meeting_id) et permission council.manage.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conseil des ministres : table council_meeting, article.council_meeting_id, permission council.manage donnée au rédacteur en chef.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE council_meeting (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) NOT NULL, slug VARCHAR(280) NOT NULL, meeting_date DATE NOT NULL, summary LONGTEXT DEFAULT NULL, meta_title VARCHAR(70) DEFAULT NULL, meta_description VARCHAR(200) DEFAULT NULL, status VARCHAR(20) NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, report_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_828D153D989D9B62 (slug), INDEX IDX_828D153D4BD2A4C0 (report_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE council_meeting ADD CONSTRAINT FK_828D153D4BD2A4C0 FOREIGN KEY (report_id) REFERENCES document (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE article ADD council_meeting_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE article ADD CONSTRAINT FK_23A0E66EE4EAAF8 FOREIGN KEY (council_meeting_id) REFERENCES council_meeting (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_23A0E66EE4EAAF8 ON article (council_meeting_id)');

        // Le rédacteur en chef gère le Conseil des ministres ; l'administrateur a
        // toutes les permissions d'office, les autres rôles se règlent depuis /admin/roles.
        $this->addSql("UPDATE app_role SET permissions = JSON_ARRAY_APPEND(permissions, '$', 'council.manage') WHERE code = 'ROLE_EDITOR_IN_CHIEF' AND NOT JSON_CONTAINS(permissions, '\"council.manage\"')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article DROP FOREIGN KEY FK_23A0E66EE4EAAF8');
        $this->addSql('DROP INDEX IDX_23A0E66EE4EAAF8 ON article');
        $this->addSql('ALTER TABLE article DROP council_meeting_id');
        $this->addSql('ALTER TABLE council_meeting DROP FOREIGN KEY FK_828D153D4BD2A4C0');
        $this->addSql('DROP TABLE council_meeting');
        $this->addSql("UPDATE app_role SET permissions = JSON_REMOVE(permissions, JSON_UNQUOTE(JSON_SEARCH(permissions, 'one', 'council.manage'))) WHERE JSON_SEARCH(permissions, 'one', 'council.manage') IS NOT NULL");
    }
}
