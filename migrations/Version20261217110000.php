<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reprend Version20261217090000 et Version20261217100000, restées sans effet en
 * production : l'adresse y avait été changée dans l'admin
 * (partenariat-vodundays). La page est donc repérée par son contenu. Sans
 * changement là où ces deux migrations ont déjà fait le travail.
 */
final class Version20261217110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One-page Vodun Days 2027 : adresse /vodundays, textes corrigés et e-mail facultatif, quelle que soit son adresse actuelle.';
    }

    public function up(Schema $schema): void
    {
        $page = $this->connection->fetchAssociative("SELECT id, form_fields FROM one_page WHERE html LIKE '%Ouidah, du 02 au 09 janvier 2027%' ORDER BY id LIMIT 1");
        // Un échec visible plutôt qu'une migration marquée faite sans l'être.
        $this->abortIf(false === $page, 'One-page Vodun Days 2027 introuvable.');

        $fields = json_decode((string) ($page['form_fields'] ?? '[]'), true, 512, \JSON_THROW_ON_ERROR) ?? [];
        $names = array_column($fields, 'name');
        if (!\in_array('email', $names, true)) {
            $after = array_search('representant', $names, true);
            array_splice($fields, false === $after ? \count($fields) : $after + 1, 0, [
                ['name' => 'email', 'label' => 'E-mail', 'type' => 'email', 'required' => false, 'options' => [], 'maxLength' => null],
            ]);
        }

        $this->addSql("UPDATE one_page SET slug = 'vodundays', html = ?, form_fields = ?, updated_at = NOW() WHERE id = ?", [
            (string) file_get_contents(__DIR__.'/onepages/vodun-days-2027-v2.html'),
            json_encode($fields, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            $page['id'],
        ]);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('L\'ancien HTML n\'est pas conservé.');
    }
}
