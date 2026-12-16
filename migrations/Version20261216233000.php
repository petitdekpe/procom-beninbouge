<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Insère une ligne sous la date, sans réécrire la page : ce qui a été modifié
 * dans l'admin est gardé. La page est repérée par ce texte, son adresse ayant
 * pu changer.
 */
final class Version20261216233000 extends AbstractMigration
{
    private const DATE = 'Ouidah, du 02 au 09 janvier 2027</p>';
    private const OFFER = "\n".'<p class="date" style="display: inline-block; margin: 14px 0 0; padding: 8px 16px; border-radius: 999px; background: #F4C430; color: #1D1D1D; font-size: 14px; line-height: 1.35; font-weight: 700">Offre valable du 20&nbsp;décembre&nbsp;2026 au&nbsp;10&nbsp;janvier&nbsp;2027</p>';

    public function getDescription(): string
    {
        return 'One-page « Partenaires Vodun Days 2027 » : dates de validité de l\'offre.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE one_page SET html = REPLACE(html, ?, ?), updated_at = NOW() WHERE html LIKE ? AND html NOT LIKE '%Offre valable du%'",
            [self::DATE, self::DATE.self::OFFER, '%'.self::DATE.'%'],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE one_page SET html = REPLACE(html, ?, '') WHERE html LIKE ?", [self::OFFER, '%'.self::OFFER.'%']);
    }
}
