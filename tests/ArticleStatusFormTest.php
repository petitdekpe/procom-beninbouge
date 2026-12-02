<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Enum\ArticleStatus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Choix du statut dans le formulaire d'article : « Publié » présélectionné pour
 * qui a la permission de publier, circuit de relecture pour les autres.
 * Base de test (suffixe « _test »), rôles issus des migrations — voir
 * CouncilMeetingTest pour la préparation.
 */
final class ArticleStatusFormTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['article_revision', 'article_document', 'article_tag', 'article', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $this->em()->persist((new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F'));
        $this->em()->persist((new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj'));
        foreach (['admin' => 'ROLE_ADMIN', 'chef' => 'ROLE_EDITOR_IN_CHIEF', 'journaliste' => 'ROLE_EDITOR'] as $name => $role) {
            $user = (new User())->setEmail($name.'@test.bj')->setDisplayName(ucfirst($name))->setRoles([$role]);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            $this->em()->persist($user);
        }
        $this->em()->flush();
    }

    public function testUserWhoCanPublishGetsPublishedPreselected(): void
    {
        foreach (['admin', 'chef'] as $who) {
            $crawler = $this->open($who, '/admin/articles/new');
            $selected = $crawler->filter('select[name="article_admin[status]"] option[selected]');
            self::assertSame('published', $selected->attr('value'), $who.' : « Publié » par défaut');

            $labels = $crawler->filter('select[name="article_admin[status]"] option')->each(static fn ($o) => trim($o->text()));
            self::assertContains('Publié', $labels);
            self::assertContains('Brouillon', $labels);
            self::assertContains('Programmé', $labels);
        }

        // Le circuit éditorial n'est pas court-circuité à la main, sauf par un administrateur.
        $labels = $this->open('chef', '/admin/articles/new')->filter('select[name="article_admin[status]"] option')->each(static fn ($o) => trim($o->text()));
        self::assertNotContains('En relecture', $labels);
        $labels = $this->open('admin', '/admin/articles/new')->filter('select[name="article_admin[status]"] option')->each(static fn ($o) => trim($o->text()));
        self::assertContains('En relecture', $labels);
    }

    public function testJournalistHasNoStatusChoiceAndStaysDraft(): void
    {
        $crawler = $this->open('journaliste', '/admin/articles/new');
        self::assertCount(0, $crawler->filter('select[name="article_admin[status]"]'));
        self::assertStringContainsString('permission de publier', (string) $this->client->getResponse()->getContent());
    }

    public function testScheduledNeedsAFutureDate(): void
    {
        $crawler = $this->open('admin', '/admin/articles/new');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['article_admin[title]'] = 'Article programmé';
        $form['article_admin[content]'] = '<p>Contenu</p>';
        $form['article_admin[category]']->select((string) $this->em()->getRepository(Category::class)->findOneBy([])->getId());
        $form['article_admin[author]']->select((string) $this->em()->getRepository(Author::class)->findOneBy([])->getId());
        $form['article_admin[status]']->select('scheduled');
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422); // formulaire réaffiché avec l'erreur, rien d'enregistré
        self::assertStringContainsString('date et une heure à venir', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(Article::class)->count([]));

        $form = $this->client->getCrawler()->selectButton('Enregistrer')->form();
        $form['article_admin[publishedAt]'] = (new \DateTimeImmutable('+2 days'))->format('Y-m-d\TH:i');
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/articles');
        self::assertSame(ArticleStatus::Scheduled, $this->em()->getRepository(Article::class)->findOneBy([])->getStatus());
    }

    private function open(string $who, string $path): \Symfony\Component\DomCrawler\Crawler
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => $who.'@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
