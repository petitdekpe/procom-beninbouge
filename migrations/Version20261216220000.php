<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Formulaires des one-pages. La page Vodun Days 2027 passe sur ce système :
 * ses champs sont déclarés, son script envoie à la nouvelle adresse et les
 * inscriptions déjà reçues dans « Messages » sont copiées (pas déplacées).
 */
final class Version20261216220000 extends AbstractMigration
{
    private const OLD_ENDPOINT = "'/partenaires/vodun-days-2027'";
    private const NEW_ENDPOINT = '`${location.pathname}/formulaire`';

    public function getDescription(): string
    {
        return 'Formulaires des one-pages : champs déclarés dans l\'admin, table one_page_submission, bascule de la page Vodun Days 2027.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE one_page ADD form_fields JSON DEFAULT NULL');
        $this->addSql("CREATE TABLE one_page_submission (id INT AUTO_INCREMENT NOT NULL, answers JSON NOT NULL, status VARCHAR(20) DEFAULT 'new' NOT NULL, spam_score INT DEFAULT 0 NOT NULL, spam_reasons JSON DEFAULT NULL, created_at DATETIME NOT NULL, one_page_id INT NOT NULL, INDEX IDX_CA3363126C5D7ECA (one_page_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB");
        $this->addSql('ALTER TABLE one_page_submission ADD CONSTRAINT FK_CA3363126C5D7ECA FOREIGN KEY (one_page_id) REFERENCES one_page (id) ON DELETE CASCADE');

        // Repérée par l'adresse d'envoi de son script : le slug a pu changer dans l'admin.
        $pageId = $this->connection->fetchOne('SELECT id FROM one_page WHERE html LIKE ? ORDER BY id LIMIT 1', ['%'.self::OLD_ENDPOINT.'%']);
        if (false === $pageId) {
            $this->write('Page Vodun Days 2027 introuvable : rien à basculer.');

            return;
        }

        $field = static fn (string $name, string $label, string $type, bool $required, ?int $maxLength = null): array => [
            'name' => $name, 'label' => $label, 'type' => $type, 'required' => $required, 'options' => [], 'maxLength' => $maxLength,
        ];
        $this->addSql(
            'UPDATE one_page SET form_fields = ?, html = REPLACE(REPLACE(html, ?, ?), ?, ?) WHERE id = ?',
            [
                $this->json([
                    $field('entreprise', 'Entreprise', 'text', true, 150),
                    $field('activite', 'Activité', 'textarea', true, 250),
                    $field('representant', 'Représentant(e)', 'text', true, 100),
                    $field('telephone', 'Téléphone', 'tel', true),
                    $field('whatsapp', 'WhatsApp', 'tel', false),
                ]),
                self::OLD_ENDPOINT,
                self::NEW_ENDPOINT,
                'page « Messages » (objet « Devenir partenaire »)',
                'page « Réponses aux formulaires »',
                $pageId,
            ],
        );

        $messages = $this->connection->fetchAllAssociative(
            "SELECT id, full_name, phone, message, status, spam_score, spam_reasons, created_at FROM contact_message WHERE message LIKE 'Inscription Vodun Days 2027%' ORDER BY id",
        );
        foreach ($messages as $message) {
            $text = str_replace("\r\n", "\n", $message['message']);
            if (1 !== preg_match('/^Inscription Vodun Days 2027\nEntreprise : (.*?)\nActivité : (.*)\nWhatsApp : ([^\n]*)$/su', $text, $parts)) {
                $this->write(\sprintf('Message %d non copié : format inattendu. Il reste dans « Messages ».', $message['id']));
                continue;
            }
            $this->addSql(
                'INSERT INTO one_page_submission (one_page_id, answers, status, spam_score, spam_reasons, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $pageId,
                    $this->json([
                        'entreprise' => $parts[1],
                        'activite' => $parts[2],
                        'representant' => $message['full_name'],
                        'telephone' => $message['phone'],
                        'whatsapp' => 'même numéro' === $parts[3] ? $message['phone'] : $parts[3],
                    ]),
                    $message['status'],
                    $message['spam_score'],
                    $message['spam_reasons'],
                    $message['created_at'],
                ],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE one_page SET html = REPLACE(html, ?, ?) WHERE html LIKE '%Vodun Days%'", [self::NEW_ENDPOINT, self::OLD_ENDPOINT]);
        $this->addSql('DROP TABLE one_page_submission');
        $this->addSql('ALTER TABLE one_page DROP form_fields');
    }

    private function json(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
