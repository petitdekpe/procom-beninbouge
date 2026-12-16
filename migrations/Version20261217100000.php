<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remplace tout le HTML de la page : le fichier reprend les corrections faites
 * dans l'admin. Le CSS n'est pas touché.
 */
final class Version20261217100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One-page /vodundays : textes corrigés, e-mail facultatif de l\'interlocuteur, nouveau remerciement.';
    }

    public function up(Schema $schema): void
    {
        $page = $this->connection->fetchAssociative("SELECT id, form_fields FROM one_page WHERE slug = 'vodundays'");
        if (false === $page) {
            $this->write('Page /vodundays introuvable : rien à modifier.');

            return;
        }

        $fields = json_decode((string) ($page['form_fields'] ?? '[]'), true, 512, \JSON_THROW_ON_ERROR) ?? [];
        $names = array_column($fields, 'name');
        if (!\in_array('email', $names, true)) {
            $after = array_search('representant', $names, true);
            array_splice($fields, false === $after ? \count($fields) : $after + 1, 0, [
                ['name' => 'email', 'label' => 'E-mail', 'type' => 'email', 'required' => false, 'options' => [], 'maxLength' => null],
            ]);
        }

        $this->addSql('UPDATE one_page SET html = ?, form_fields = ?, updated_at = NOW() WHERE id = ?', [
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
