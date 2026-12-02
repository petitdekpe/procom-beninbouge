<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conseil des ministres : second document facultatif « Les grandes décisions »
 * (council_meeting.decisions_id), à côté du compte rendu (report_id). Les
 * deux sont désormais facultatifs.
 */
final class Version20261202110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conseil des ministres : colonne decisions_id (document « Les grandes décisions »).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_meeting ADD decisions_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE council_meeting ADD CONSTRAINT FK_828D153DB8C9DB58 FOREIGN KEY (decisions_id) REFERENCES document (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_828D153DB8C9DB58 ON council_meeting (decisions_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_meeting DROP FOREIGN KEY FK_828D153DB8C9DB58');
        $this->addSql('DROP INDEX IDX_828D153DB8C9DB58 ON council_meeting');
        $this->addSql('ALTER TABLE council_meeting DROP decisions_id');
    }
}
