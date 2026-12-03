<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Enum\ArticleStatus;
use App\Entity\User;
use App\Repository\ArticleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Un article tient dans trois catégories au plus : la principale (obligatoire)
 * et deux supplémentaires. Base de test (suffixe « _test »), rôles issus des
 * migrations — voir CouncilMeetingTest pour la préparation.
 */
final class ArticleCategoriesTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    /** @var array<string, int> id des catégories par slug */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['article_revision', 'article_document', 'article_tag', 'article_extra_category', 'article', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        foreach (['societe' => 'Société', 'culture' => 'Culture', 'sport' => 'Sport', 'economie' => 'Économie'] as $slug => $name) {
            $category = (new Category())->setName($name)->setSlug($slug)->setColor('#0B6E4F');
            $this->em()->persist($category);
            $this->em()->flush();
            $this->ids[$slug] = $category->getId();
        }
        $this->em()->persist((new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj'));
        $user = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin')->setRoles(['ROLE_ADMIN']);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em()->persist($user);
        $this->em()->flush();
    }

    public function testArticleIsListedInItsThreeCategoriesAndNoOther(): void
    {
        $this->submitArticle('societe', ['culture', 'sport']);

        self::assertResponseRedirects('/admin/articles');
        $article = $this->em()->getRepository(Article::class)->findOneBy([]);
        self::assertSame('societe', $article->getCategory()->getSlug());
        self::assertSame(['societe', 'culture', 'sport'], array_map(static fn (Category $c) => $c->getSlug(), $article->allCategories()));

        foreach (['societe', 'culture', 'sport'] as $slug) {
            $this->client->request('GET', '/rubrique/'.$slug);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Article multi-rubriques', (string) $this->client->getResponse()->getContent(), 'présent dans la rubrique '.$slug);
        }

        $this->client->request('GET', '/rubrique/economie');
        self::assertStringNotContainsString('Article multi-rubriques', (string) $this->client->getResponse()->getContent());

        // Une seule occurrence par page, malgré les jointures : pas de doublon.
        $articles = static::getContainer()->get(ArticleRepository::class);
        self::assertCount(1, $articles->findLatestPublishedByCategory($this->category('culture'), 10));
    }

    public function testMoreThanTwoExtraCategoriesIsRefused(): void
    {
        $this->submitArticle('societe', ['culture', 'sport', 'economie']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('3 catégories au maximum', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(Article::class)->count([]));
    }

    public function testMainCategoryCannotAlsoBeExtra(): void
    {
        $this->submitArticle('societe', ['societe']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ne peut pas être aussi une catégorie supplémentaire', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(Article::class)->count([]));
    }

    public function testExtraCategoriesAreOptionalAndEditable(): void
    {
        $this->submitArticle('societe', []);
        self::assertResponseRedirects('/admin/articles');
        $article = $this->em()->getRepository(Article::class)->findOneBy([]);
        self::assertCount(0, $article->getExtraCategories());

        $crawler = $this->client->request('GET', '/admin/articles/'.$article->getId().'/edit');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['article_admin[extraCategories]']->select([(string) $this->ids['sport']]);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/articles');

        $this->em()->clear();
        $article = $this->em()->getRepository(Article::class)->findOneBy([]);
        self::assertSame(['sport'], $article->getExtraCategories()->map(static fn (Category $c) => $c->getSlug())->toArray());
    }

    public function testRelatedArticlesShareAnyOfTheCategories(): void
    {
        $author = $this->em()->getRepository(Author::class)->findOneBy([]);
        $main = $this->persistArticle('Principal', 'societe', ['culture'], $author);
        $viaExtra = $this->persistArticle('Lié par rubrique supplémentaire', 'sport', ['culture'], $author);
        $viaPrincipal = $this->persistArticle('Lié par rubrique principale', 'culture', [], $author);
        $this->persistArticle('Sans rapport', 'economie', [], $author);
        $this->em()->flush();

        $titles = array_map(
            static fn (Article $a) => $a->getTitle(),
            static::getContainer()->get(ArticleRepository::class)->findRelated($main),
        );
        sort($titles);

        self::assertSame(['Lié par rubrique principale', 'Lié par rubrique supplémentaire'], $titles);
    }

    /**
     * @param list<string> $extraSlugs
     */
    private function submitArticle(string $mainSlug, array $extraSlugs): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $crawler = $this->client->request('GET', '/admin/articles/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Enregistrer')->form();
        $form['article_admin[title]'] = 'Article multi-rubriques';
        $form['article_admin[content]'] = '<p>Contenu</p>';
        $form['article_admin[category]']->select((string) $this->ids[$mainSlug]);
        $form['article_admin[author]']->select((string) $this->em()->getRepository(Author::class)->findOneBy([])->getId());
        if ([] !== $extraSlugs) {
            $form['article_admin[extraCategories]']->select(array_map(fn (string $slug) => (string) $this->ids[$slug], $extraSlugs));
        }
        $this->client->submit($form);
    }

    /**
     * @param list<string> $extraSlugs
     */
    private function persistArticle(string $title, string $mainSlug, array $extraSlugs, Author $author): Article
    {
        $article = (new Article())
            ->setTitle($title)
            ->setSlug(strtolower(str_replace(' ', '-', $title)))
            ->setContent('<p>Contenu</p>')
            ->setCategory($this->category($mainSlug))
            ->setAuthor($author)
            ->setStatus(ArticleStatus::Published)
            ->setPublishedAt(new \DateTimeImmutable('-1 hour'));
        foreach ($extraSlugs as $slug) {
            $article->addExtraCategory($this->category($slug));
        }
        $this->em()->persist($article);

        return $article;
    }

    private function category(string $slug): Category
    {
        return $this->em()->getRepository(Category::class)->find($this->ids[$slug]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
