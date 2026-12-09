<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nouvelle permission « articles.publish_direct » (publier sans passer par la
 * relecture et la correction). Jusqu'ici, ce droit était inclus dans
 * « articles.publish » : les rôles qui l'avaient la gardent, rien ne change
 * pour eux tant qu'on ne la leur retire pas.
 */
final class Version20261209120000 extends AbstractMigration
{
    private const PERMISSION = 'articles.publish_direct';

    public function getDescription(): string
    {
        return 'Rôles : permission « Publier directement », donnée aux rôles qui avaient « articles.publish ».';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, permissions FROM app_role') as $role) {
            $permissions = json_decode((string) $role['permissions'], true, 512, \JSON_THROW_ON_ERROR);
            if (\in_array('articles.publish', $permissions, true) && !\in_array(self::PERMISSION, $permissions, true)) {
                $permissions[] = self::PERMISSION;
                $this->addSql('UPDATE app_role SET permissions = ? WHERE id = ?', [json_encode($permissions, \JSON_THROW_ON_ERROR), $role['id']]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, permissions FROM app_role') as $role) {
            $permissions = json_decode((string) $role['permissions'], true, 512, \JSON_THROW_ON_ERROR);
            $kept = array_values(array_diff($permissions, [self::PERMISSION]));
            if ($kept !== $permissions) {
                $this->addSql('UPDATE app_role SET permissions = ? WHERE id = ?', [json_encode($kept, \JSON_THROW_ON_ERROR), $role['id']]);
            }
        }
    }
}
