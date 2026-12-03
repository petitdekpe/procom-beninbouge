<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Role;
use App\Entity\Tag;
use App\Entity\User;
use App\Service\TagResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Création de tags « à la volée » depuis le formulaire d'article (champ
 * « Nouveaux tags »). Base de test (suffixe « _test »), rôles issus des
 * migrations — voir CouncilMeetingTest pour la préparation.
 */
final class ArticleNewTagsTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['article_revision', 'article_document', 'article_tag', 'media_tag', 'article', 'tag', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement("DELETE FROM `app_role` WHERE code = 'ROLE_TEST_SANS_TAGS'");
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $this->em()->persist((new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F'));
        $this->em()->persist((new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj'));
        $this->em()->persist((new Tag())->setName('Musique')->setSlug('musique'));
        foreach (['admin' => 'ROLE_ADMIN', 'journaliste' => 'ROLE_EDITOR'] as $name => $role) {
            $user = (new User())->setEmail($name.'@test.bj')->setDisplayName(ucfirst($name))->setRoles([$role]);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            $this->em()->persist($user);
        }
        $this->em()->flush();
    }

    public function testParseNamesCleansAndDeduplicates(): void
    {
        self::assertSame([], TagResolver::parseNames(null));
        self::assertSame([], TagResolver::parseNames(' , ;  '));
        self::assertSame(
            ['Fespaco', 'Cinéma', 'Culture béninoise'],
            TagResolver::parseNames("#Fespaco, Cinéma ;  # Culture   béninoise\n cinéma ,"),
        );
    }

    public function testNewTagsAreCreatedAndAttachedAndExistingOnesReused(): void
    {
        $this->submitArticle('admin', 'Fespaco, Cinéma, MUSIQUE, fespaco');

        self::assertResponseRedirects('/admin/articles');
        $article = $this->em()->getRepository(Article::class)->findOneBy([]);
        $names = $article->getTags()->map(static fn (Tag $t) => $t->getName())->toArray();
        sort($names);
        self::assertSame(['Cinéma', 'Fespaco', 'Musique'], $names, 'MUSIQUE réutilise le tag existant, fespaco n’est pas dupliqué');

        self::assertSame(3, $this->em()->getRepository(Tag::class)->count([]), 'seuls Fespaco et Cinéma sont nouveaux');
        self::assertNotNull($this->em()->getRepository(Tag::class)->findOneBy(['slug' => 'cinema']));
    }

    public function testTooLongTagIsRefusedAndNothingIsSaved(): void
    {
        $this->submitArticle('admin', str_repeat('a', 51));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('trop long', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(Article::class)->count([]));
        self::assertSame(1, $this->em()->getRepository(Tag::class)->count([]), 'aucun tag créé');
    }

    public function testFieldFollowsTheTaxonomyPermission(): void
    {
        // Le journaliste de la migration détient taxonomy.manage : il crée des tags.
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'journaliste@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $crawler = $this->client->request('GET', '/admin/articles/new');
        self::assertCount(1, $crawler->filter('input[name="article_admin[newTags]"]'));

        // Un rôle qui n'écrit que des articles choisit parmi les tags existants, sans en créer.
        $this->em()->persist((new Role())->setCode('ROLE_TEST_SANS_TAGS')->setLabel('Sans tags')->setPermissions(['articles.write']));
        $user = (new User())->setEmail('sanstags@test.bj')->setDisplayName('Sanstags')->setRoles(['ROLE_TEST_SANS_TAGS']);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em()->persist($user);
        $this->em()->flush();

        $this->client->setServerParameters(['PHP_AUTH_USER' => 'sanstags@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $crawler = $this->client->request('GET', '/admin/articles/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="article_admin[newTags]"]'));
        self::assertCount(1, $crawler->filter('select[name="article_admin[tags][]"]'));
    }

    private function submitArticle(string $who, string $newTags): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => $who.'@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $crawler = $this->client->request('GET', '/admin/articles/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Enregistrer')->form();
        $form['article_admin[title]'] = 'Article avec tags';
        $form['article_admin[content]'] = '<p>Contenu</p>';
        $form['article_admin[category]']->select((string) $this->em()->getRepository(Category::class)->findOneBy([])->getId());
        $form['article_admin[author]']->select((string) $this->em()->getRepository(Author::class)->findOneBy([])->getId());
        $form['article_admin[newTags]'] = $newTags;
        $this->client->submit($form);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
