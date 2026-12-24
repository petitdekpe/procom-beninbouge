<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Accès des applications d'IA (Claude) : applications inscrites auprès du
 * serveur OAuth du site et autorisations données par la rédaction
 * (App\Entity\AiClient, App\Entity\AiGrant).
 */
final class Version20261224142625 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Accès IA : tables ai_client et ai_grant (OAuth du serveur MCP).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ai_client (id INT AUTO_INCREMENT NOT NULL, client_id VARCHAR(64) NOT NULL, secret_hash VARCHAR(64) DEFAULT NULL, name VARCHAR(120) NOT NULL, redirect_uris JSON NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_C1AE067119EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE ai_grant (id INT AUTO_INCREMENT NOT NULL, access_token_hash VARCHAR(64) NOT NULL, access_expires_at DATETIME NOT NULL, refresh_token_hash VARCHAR(64) NOT NULL, refresh_expires_at DATETIME NOT NULL, password_fingerprint VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NOT NULL, user_id INT NOT NULL, client_id INT NOT NULL, UNIQUE INDEX UNIQ_95B25D099982CF5B (access_token_hash), UNIQUE INDEX UNIQ_95B25D097288F9EC (refresh_token_hash), INDEX IDX_95B25D09A76ED395 (user_id), INDEX IDX_95B25D0919EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ai_grant ADD CONSTRAINT FK_95B25D09A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE ai_grant ADD CONSTRAINT FK_95B25D0919EB6921 FOREIGN KEY (client_id) REFERENCES ai_client (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_grant DROP FOREIGN KEY FK_95B25D09A76ED395');
        $this->addSql('ALTER TABLE ai_grant DROP FOREIGN KEY FK_95B25D0919EB6921');
        $this->addSql('DROP TABLE ai_client');
        $this->addSql('DROP TABLE ai_grant');
    }
}
