<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Menu principal géré dans l\'admin, avec sous-menus : table menu_item et menu de départ (Accueil, Bénin, Vidéos, Annonces, Documenthèque).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE menu_item (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(60) NOT NULL, target VARCHAR(60) DEFAULT NULL, url VARCHAR(500) DEFAULT NULL, icon VARCHAR(20) DEFAULT NULL, image VARCHAR(255) DEFAULT NULL, image_dark VARCHAR(255) DEFAULT NULL, show_label TINYINT NOT NULL, position SMALLINT NOT NULL, enabled TINYINT NOT NULL, parent_id INT DEFAULT NULL, INDEX IDX_D754D550727ACA70 (parent_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE menu_item ADD CONSTRAINT FK_D754D550727ACA70 FOREIGN KEY (parent_id) REFERENCES menu_item (id) ON DELETE CASCADE');

        $this->addSql("INSERT INTO menu_item (label, target, show_label, position, enabled) VALUES ('Accueil', 'app_home', 1, 0, 1), ('Vidéos', 'app_videos', 1, 2, 1), ('Annonces', 'app_announcement_index', 1, 3, 1), ('Documenthèque', 'app_document_library', 1, 4, 1)");
        $this->addSql("INSERT INTO menu_item (label, target, show_label, position, enabled) SELECT name, CONCAT('category:', id), 1, 1, 1 FROM category WHERE slug = 'benin'");

        // Les entrées retirées du premier niveau restent accessibles en sous-menu.
        $this->addSql("INSERT INTO menu_item (label, target, show_label, position, enabled, parent_id) SELECT 'Récap', 'app_recap_index', 1, 0, 1, id FROM menu_item WHERE target = 'app_videos'");
        $this->addSql("INSERT INTO menu_item (label, target, image, image_dark, show_label, position, enabled, parent_id) SELECT 'Focus emploi', 'app_focus_emploi', 'images/logo-focus-emploi-couleur.png', 'images/logo-focus-emploi-blanc.png', 0, 0, 1, id FROM menu_item WHERE target = 'app_announcement_index'");
        $this->addSql("INSERT INTO menu_item (label, target, show_label, position, enabled, parent_id) SELECT 'Dossiers', 'app_dossier_index', 1, 0, 1, id FROM menu_item WHERE target LIKE 'category:%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE menu_item DROP FOREIGN KEY FK_D754D550727ACA70');
        $this->addSql('DROP TABLE menu_item');
    }
}
