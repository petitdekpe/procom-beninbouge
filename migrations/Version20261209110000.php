<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Permissions individuelles : accordées ou retirées à un compte, en plus de ses rôles.
 */
final class Version20261209110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comptes : permissions accordées en plus et permissions retirées, indépendamment des rôles.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD extra_permissions JSON DEFAULT NULL, ADD denied_permissions JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP extra_permissions, DROP denied_permissions');
    }
}
