<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Messages « Nous joindre » : qualification (nouveau, en cours, traité, spam) et score de spam avec ses raisons.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE contact_message ADD status VARCHAR(20) DEFAULT 'new' NOT NULL, ADD spam_score INT DEFAULT 0 NOT NULL, ADD spam_reasons JSON DEFAULT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contact_message DROP status, DROP spam_score, DROP spam_reasons');
    }
}
