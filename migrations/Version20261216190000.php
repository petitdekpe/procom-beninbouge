<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la one-page des partenaires des Vodun Days 2027. Son code est dans
 * migrations/onepages/ ; une fois en base, il se modifie dans l'admin
 * (/admin/onepages). Images : public/images/vodun-days-2027/.
 */
final class Version20261216190000 extends AbstractMigration
{
    private const SLUG = 'partenaires-vodun-days-2027';

    public function getDescription(): string
    {
        return 'One-page « Partenaires Vodun Days 2027 », publiée, avec son logo animé à côté du menu.';
    }

    public function up(Schema $schema): void
    {
        // Première place libre à côté du menu. Si les deux sont prises, la page
        // est en ligne sans logo : le choix de l'échange se fait dans l'admin.
        $this->addSql(
            "INSERT INTO one_page (title, slug, meta_description, html, css, logo, logo_effect, header_slot, published, created_at, updated_at)
            SELECT 'Partenaires Vodun Days 2027', ?, ?, ?, ?, '/images/vodun-days-2027/icone.gif', 'none',
                CASE
                    WHEN NOT EXISTS (SELECT 1 FROM one_page WHERE header_slot = 1 AND published = 1) THEN 1
                    WHEN NOT EXISTS (SELECT 1 FROM one_page WHERE header_slot = 2 AND published = 1) THEN 2
                END,
                1, NOW(), NOW()
            FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM one_page WHERE slug = ?)",
            [
                self::SLUG,
                'Vodun Days 2027 à Ouidah : inscrivez votre entreprise avec Bénin Bouge.',
                (string) file_get_contents(__DIR__.'/onepages/vodun-days-2027.html'),
                (string) file_get_contents(__DIR__.'/onepages/vodun-days-2027.css'),
                self::SLUG,
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM one_page WHERE slug = ?', [self::SLUG]);
    }
}
