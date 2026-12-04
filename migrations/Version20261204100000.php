<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Régie : emplacement des publicités, historique des transactions de paiement
 * et rappel d'expiration des annonces, capacités des options d'accueil, et
 * suppression de l'entité AdSlot (jamais affichée sur le site).
 */
final class Version20261204100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Régie : home_banner.placement, announcement.transaction_history et expiry_notice_sent_at, capacités des options d\'accueil, suppression de ad_slot.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ad_slot DROP FOREIGN KEY FK_14C172029393F8FE');
        $this->addSql('ALTER TABLE ad_slot DROP FOREIGN KEY FK_14C172027294869C');
        $this->addSql('DROP TABLE ad_slot');

        $this->addSql("ALTER TABLE home_banner ADD placement VARCHAR(30) DEFAULT 'home_slider' NOT NULL");
        $this->addSql('ALTER TABLE announcement ADD transaction_history LONGTEXT DEFAULT NULL, ADD expiry_notice_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE site_settings ADD announcement_home_card_capacity INT DEFAULT 6 NOT NULL, ADD announcement_popup_capacity INT DEFAULT 8 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE site_settings DROP announcement_home_card_capacity, DROP announcement_popup_capacity');
        $this->addSql('ALTER TABLE announcement DROP transaction_history, DROP expiry_notice_sent_at');
        $this->addSql('ALTER TABLE home_banner DROP placement');

        $this->addSql('CREATE TABLE ad_slot (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(20) NOT NULL, placement VARCHAR(100) NOT NULL, creative_url VARCHAR(255) DEFAULT NULL, target_url VARCHAR(255) DEFAULT NULL, start_at DATETIME NOT NULL, end_at DATETIME DEFAULT NULL, active TINYINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, partner_id INT NOT NULL, article_id INT DEFAULT NULL, INDEX IDX_14C172029393F8FE (partner_id), INDEX IDX_14C172027294869C (article_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ad_slot ADD CONSTRAINT FK_14C172029393F8FE FOREIGN KEY (partner_id) REFERENCES partner (id)');
        $this->addSql('ALTER TABLE ad_slot ADD CONSTRAINT FK_14C172027294869C FOREIGN KEY (article_id) REFERENCES article (id) ON DELETE SET NULL');
    }
}
