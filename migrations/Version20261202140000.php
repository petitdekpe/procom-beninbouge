<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Conseil des ministres : photo facultative d'une nomination (council_appointment.photo).
 */
final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conseil des ministres : colonne photo sur council_appointment.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_appointment ADD photo VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE council_appointment DROP photo');
    }
}
