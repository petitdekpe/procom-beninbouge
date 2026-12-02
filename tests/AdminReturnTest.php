<?php

namespace App\Tests;

use App\Admin\AdminReturn;
use App\Entity\CouncilMeeting;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * « Retour à la page précédente » de l'admin : après l'enregistrement d'un
 * formulaire, on revient à la page d'où l'on était parti (avec ses
 * paramètres), propre à chaque formulaire, jamais ailleurs que dans /admin. Base de test, voir
 * CouncilMeetingTest pour la préparation.
 */
final class AdminReturnTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['council_appointment', 'council_meeting', 'document', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();

        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    public function testSavingReturnsToThePageTheFormWasOpenedFrom(): void
    {
        $crawler = $this->openForm('/admin/conseils-des-ministres/new', '/admin/articles?tri=ancien');
        self::assertSame('/admin/articles?tri=ancien', $crawler->filter('#bo-app')->attr('data-back'), 'Annuler et Fermer y ramènent aussi');

        $this->submitNewCouncil($crawler);
        self::assertResponseRedirects('/admin/articles?tri=ancien');
        self::assertSame(1, $this->em()->getRepository(CouncilMeeting::class)->count([]));
    }

    public function testOtherPagesVisitedMeanwhileDoNotChangeWhereAFormReturns(): void
    {
        // Deux « onglets » : on visite d'autres listes, mais le formulaire garde la sienne.
        $this->client->request('GET', '/admin/conseils-des-ministres');
        $crawler = $this->openForm('/admin/conseils-des-ministres/new', '/admin/conseils-des-ministres');
        $this->client->request('GET', '/admin/authors');
        $this->client->request('GET', '/admin/documents');

        $this->submitNewCouncil($crawler);
        self::assertResponseRedirects('/admin/conseils-des-ministres');
    }

    public function testAnInvalidSubmissionKeepsTheOrigin(): void
    {
        $crawler = $this->openForm('/admin/conseils-des-ministres/new', '/admin/documents?q=pdf');
        $form = $crawler->selectButton('Enregistrer')->form(['council_meeting_admin[meetingDate]' => '']);
        $values = $form->getPhpValues() + [AdminReturn::FIELD => '/admin/documents?q=pdf'];
        $crawler = $this->client->request('POST', $form->getUri(), $values, $form->getPhpFiles(), ['HTTP_REFERER' => 'http://localhost/admin/conseils-des-ministres/new']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('/admin/documents?q=pdf', $crawler->filter('#bo-app')->attr('data-back'), 'l’origine survit à l’erreur de saisie');
    }

    public function testFormAndActionPagesAreNeverAnOrigin(): void
    {
        foreach (['/admin/conseils-des-ministres/new', '/admin/articles/corbeille/../new', '/admin/newsletter/export.csv', '/admin/profile'] as $referer) {
            $crawler = $this->openForm('/admin/conseils-des-ministres/new', $referer);
            self::assertSame('', $crawler->filter('#bo-app')->attr('data-back'), $referer);
        }
    }

    public function testWithoutAnOriginTheDefaultListIsUsed(): void
    {
        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        self::assertSame('', $crawler->filter('#bo-app')->attr('data-back'));
        $this->submitNewCouncil($crawler);

        self::assertResponseRedirects('/admin/conseils-des-ministres');
    }

    public function testAnExternalOrMalformedReturnAddressIsIgnored(): void
    {
        foreach (['//evil.example/x', 'https://evil.example/', '/admin//x', '/administrator', '/admin\evil'] as $value) {
            $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
            $form = $crawler->selectButton('Enregistrer')->form(['council_meeting_admin[meetingDate]' => '2026-12-02']);
            $this->client->request('POST', $form->getUri(), $form->getPhpValues() + [AdminReturn::FIELD => $value], $form->getPhpFiles());
            self::assertResponseRedirects('/admin/conseils-des-ministres', null, $value);
            $this->em()->getConnection()->executeStatement('DELETE FROM council_meeting');
        }

        // Une page d'un autre site n'est pas une origine non plus.
        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new', [], [], ['HTTP_REFERER' => 'https://evil.example/admin/articles']);
        self::assertSame('', $crawler->filter('#bo-app')->attr('data-back'));
    }

    /** Ouvre un formulaire comme le ferait un clic depuis la page $from. */
    private function openForm(string $url, string $from): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $this->client->request('GET', $url, [], [], ['HTTP_REFERER' => 'http://localhost'.$from]);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** Envoie le formulaire comme le navigateur : le script de la page y ajoute l'origine (data-back). */
    private function submitNewCouncil(\Symfony\Component\DomCrawler\Crawler $crawler): void
    {
        $form = $crawler->selectButton('Enregistrer')->form(['council_meeting_admin[meetingDate]' => '2026-12-02']);
        $values = $form->getPhpValues();
        $back = (string) $crawler->filter('#bo-app')->attr('data-back');
        if ('' !== $back) {
            $values[AdminReturn::FIELD] = $back;
        }
        $this->client->request('POST', $form->getUri(), $values, $form->getPhpFiles());
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
