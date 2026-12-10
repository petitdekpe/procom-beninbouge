<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Page « Facturation » : demandes de devis des clients (prestations choisies, tarif pratiqué, prix proposé), table billing_request.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE billing_request (id INT AUTO_INCREMENT NOT NULL, full_name VARCHAR(100) NOT NULL, phone VARCHAR(20) NOT NULL, email VARCHAR(180) DEFAULT NULL, organization VARCHAR(150) DEFAULT NULL, message LONGTEXT DEFAULT NULL, items JSON NOT NULL, list_total_ttc INT DEFAULT 0 NOT NULL, offer_total_ttc INT DEFAULT 0 NOT NULL, has_offer TINYINT DEFAULT 0 NOT NULL, is_read TINYINT NOT NULL, status VARCHAR(20) DEFAULT \'new\' NOT NULL, spam_score INT DEFAULT 0 NOT NULL, spam_reasons JSON DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE billing_request');
    }
}
