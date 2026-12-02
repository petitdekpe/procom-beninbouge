<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conseil des ministres : table council_appointment (nominations : nom, poste, bio facultative).
 */
final class Version20261202130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conseil des ministres : table council_appointment (nominations).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE council_appointment (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(160) NOT NULL, position VARCHAR(255) NOT NULL, bio LONGTEXT DEFAULT NULL, sort_order INT DEFAULT 0 NOT NULL, council_meeting_id INT NOT NULL, INDEX IDX_B46E5092EE4EAAF8 (council_meeting_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE council_appointment ADD CONSTRAINT FK_COUNCIL_APPT_MEETING FOREIGN KEY (council_meeting_id) REFERENCES council_meeting (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE council_appointment');
    }
}
