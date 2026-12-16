<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'ancienne adresse redirige vers la nouvelle, voir
 * App\Controller\OnePageController::legacy().
 */
final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One-page « Partenaires Vodun Days 2027 » : adresse /vodundays.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE one_page SET slug = 'vodundays', updated_at = NOW() WHERE slug = 'partenaires-vodun-days-2027'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE one_page SET slug = 'partenaires-vodun-days-2027' WHERE slug = 'vodundays'");
    }
}
