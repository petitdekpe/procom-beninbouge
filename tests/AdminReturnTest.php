<?php

namespace App\Tests;

use App\Entity\CouncilMeeting;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * « Retour à la page précédente » de l'admin : après l'enregistrement d'un
 * formulaire, on revient à la dernière page de consultation visitée (avec ses
 * paramètres), jamais ailleurs que dans /admin. Base de test, voir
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
        foreach (['council_meeting', 'document', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();

        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    public function testSavingAFormReturnsToThePreviousListWithItsParameters(): void
    {
        $this->client->request('GET', '/admin/articles?tri=ancien');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->client->getCookieJar()->get('bo_back', '/admin'), 'la liste visitée est mémorisée');

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        self::assertResponseIsSuccessful();
        self::assertSame('/admin/articles?tri=ancien', $crawler->filter('#bo-app')->attr('data-back'), 'Annuler et Fermer y ramènent aussi');

        $this->submitNewCouncil($crawler);
        self::assertResponseRedirects('/admin/articles?tri=ancien');
        self::assertSame(1, $this->em()->getRepository(CouncilMeeting::class)->count([]));
    }

    public function testFormPagesAreNeverRememberedAsThePreviousPage(): void
    {
        $this->client->request('GET', '/admin/conseils-des-ministres');
        $this->client->request('GET', '/admin/conseils-des-ministres/new');

        self::assertSame('/admin/conseils-des-ministres', rawurldecode((string) $this->client->getCookieJar()->get('bo_back', '/admin')->getValue()));
    }

    public function testWithoutAPreviousPageTheDefaultListIsUsed(): void
    {
        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        $this->submitNewCouncil($crawler);

        self::assertResponseRedirects('/admin/conseils-des-ministres');
    }

    public function testAnExternalOrMalformedReturnAddressIsIgnored(): void
    {
        foreach (['//evil.example/x', 'https://evil.example/', '/admin//x', '/administrator', '/admin\evil'] as $value) {
            $this->client->getCookieJar()->set(new Cookie('bo_back', rawurlencode($value), null, '/admin'));

            $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
            self::assertSame('', $crawler->filter('#bo-app')->attr('data-back'), $value);

            $this->submitNewCouncil($crawler);
            self::assertResponseRedirects('/admin/conseils-des-ministres', null, $value);
            $this->em()->getConnection()->executeStatement('DELETE FROM council_meeting');
        }
    }

    private function submitNewCouncil(\Symfony\Component\DomCrawler\Crawler $crawler): void
    {
        $form = $crawler->selectButton('Enregistrer')->form(['council_meeting_admin[meetingDate]' => '2026-12-02']);
        $this->client->submit($form);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
