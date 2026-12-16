<?php

namespace App\Tests;

use App\Entity\ContactMessage;
use App\Entity\Enum\ContactStatus;
use App\Entity\Enum\ContactSubject;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Formulaire de la one-page « Partenaires Vodun Days 2027 ». Base de test
 * (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class VodunDaysPartnerTest extends WebTestCase
{
    private const FIELDS = [
        'entreprise' => 'Les Saveurs de Ouidah',
        'activite' => 'Plats du terroir et jus locaux',
        'representant' => 'Afi HOUNKPATIN',
        'telephone' => '01 97 45 12 36',
        'whatsapp' => '01 97 45 12 36',
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');
        $connection->executeStatement('DELETE FROM contact_message');
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testRegistrationBecomesAPartnershipMessage(): void
    {
        $this->send(['whatsapp' => '+33 6 12 34 56 78']);
        self::assertResponseStatusCodeSame(201);

        $messages = $this->messages();
        self::assertCount(1, $messages);
        self::assertSame('Afi HOUNKPATIN', $messages[0]->getFullName());
        self::assertSame('+2290197451236', $messages[0]->getPhone());
        self::assertSame(ContactSubject::Partnership, $messages[0]->getSubject());
        self::assertSame(ContactStatus::New, $messages[0]->getStatus());
        self::assertSame("Inscription Vodun Days 2027\nEntreprise : Les Saveurs de Ouidah\nActivité : Plats du terroir et jus locaux\nWhatsApp : +33612345678", $messages[0]->getMessage());
    }

    public function testPhoneIsAcceptedInItsUsualForms(): void
    {
        foreach (['+229 01 97 45 12 36', '00229 0197451236', '229 01 97 45 12 36'] as $phone) {
            $this->send(['telephone' => $phone, 'entreprise' => 'Entreprise '.$phone]);
            self::assertResponseStatusCodeSame(201);
        }
        foreach ($this->messages() as $message) {
            self::assertSame('+2290197451236', $message->getPhone());
            self::assertStringContainsString('WhatsApp : même numéro', (string) $message->getMessage());
        }
    }

    public function testIncompleteRegistrationIsRefusedWithAReason(): void
    {
        foreach ([['entreprise' => ' '], ['activite' => str_repeat('a', 251)], ['representant' => ''], ['telephone' => '123'], ['telephone' => '+229 01 9745'], ['whatsapp' => '+229 01 9745']] as $fields) {
            $this->send($fields);
            self::assertResponseStatusCodeSame(422);
            self::assertNotEmpty(json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        }
        self::assertCount(0, $this->messages());
    }

    public function testHoneypotIsIgnoredSilently(): void
    {
        $this->send(['site' => 'https://robot.example']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->messages());
    }

    /** @param array<string, string> $fields */
    private function send(array $fields): void
    {
        $this->client->request('POST', '/partenaires/vodun-days-2027', $fields + self::FIELDS);
    }

    /** @return list<ContactMessage> */
    private function messages(): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(ContactMessage::class)->findAll();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
