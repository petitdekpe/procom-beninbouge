<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Enum\AdPlacement;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\HomeSectionType;
use App\Entity\HomeBanner;
use App\Entity\HomeSection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Tous les articles » (/articles) : liste publique paginée, recherche et filtre
 * par rubrique. Base de test (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class ArticleIndexTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $serial = 0;
    private Author $author;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ad_event', 'home_banner', 'home_section', 'article_revision', 'article_document', 'article_tag', 'article_extra_category', 'article', 'author', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $this->author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        $this->em()->persist($this->author);
        $this->em()->flush();
    }

    public function testListsPublishedArticlesNewestFirstOnPages(): void
    {
        $society = $this->category('societe', 'Société');
        for ($i = 1; $i <= 20; ++$i) {
            $this->article('Article numéro '.$i, $society, publishedAgo: 100 - $i);
        }
        $this->article('Brouillon secret', $society, ArticleStatus::Draft);

        $crawler = $this->client->request('GET', '/articles');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSelectorTextContains('h1', 'Tous les articles');
        self::assertCount(18, $crawler->filter('.bb-grid-3 > *'), '18 articles par page');
        self::assertStringContainsString('Article numéro 20', $html, 'le plus récent est en premier');
        self::assertStringNotContainsString('Article numéro 2<', $html, 'les plus anciens sont page 2');
        self::assertStringNotContainsString('Brouillon secret', $html);
        self::assertStringContainsString('20 articles', $html);
        self::assertStringNotContainsString('noindex', $html, 'la liste complète reste indexable');

        $crawler = $this->client->request('GET', '/articles?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.bb-grid-3 > *'));
        self::assertStringContainsString('Article numéro 1<', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/articles?page=99');
        self::assertResponseRedirects('/articles?page=2', 302, 'page hors limites : retour à la dernière page');

        $this->client->request('GET', '/articles?page=abc');
        self::assertResponseIsSuccessful('une page non numérique retombe sur la page 1');
    }

    public function testSearchMatchesEveryWordAndTakesSpecialCharactersLiterally(): void
    {
        $society = $this->category('societe', 'Société');
        $this->article('Le marché de Dantokpa rouvre', $society, content: '<p>Les commerçants reviennent.</p>');
        $this->article('Football : les Écureuils s\'imposent', $society, content: '<p>Victoire à Cotonou devant le marché.</p>');
        $this->article('Remise à 50% sur les billets', $society);

        $this->client->request('GET', '/articles', ['q' => 'marché']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Dantokpa', $html, 'trouvé dans le titre');
        self::assertStringContainsString('Écureuils', $html, 'trouvé dans le texte');
        self::assertStringContainsString('noindex', $html, 'une recherche n\'est pas indexée');
        self::assertStringContainsString('2 articles pour « marché »', $html);

        $this->client->request('GET', '/articles', ['q' => 'marché Cotonou']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Dantokpa', $html, 'tous les mots doivent être présents');
        self::assertStringContainsString('Écureuils', $html);

        $this->client->request('GET', '/articles', ['q' => '50%']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Remise à 50%', $html);
        self::assertStringNotContainsString('Dantokpa', $html, '« % » n\'est pas un joker');

        $this->client->request('GET', '/articles', ['q' => '_']);
        self::assertStringContainsString('Aucun article ne correspond', (string) $this->client->getResponse()->getContent(), '« _ » n\'est pas un joker');

        $this->client->request('GET', '/articles', ['q' => 'introuvable']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun article ne correspond', (string) $this->client->getResponse()->getContent());
    }

    public function testCategoryFilterIncludesExtraCategoriesAndIgnoresUnknownSlugs(): void
    {
        $society = $this->category('societe', 'Société');
        $culture = $this->category('culture', 'Culture');
        $this->article('Article société', $society);
        $this->article('Article culture', $culture);
        $this->article('Article partagé', $society, extra: $culture);

        $this->client->request('GET', '/articles', ['rubrique' => 'culture']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Article culture', $html);
        self::assertStringContainsString('Article partagé', $html, 'une rubrique supplémentaire compte, comme sur la page de la rubrique');
        self::assertStringNotContainsString('Article société', $html);
        self::assertStringContainsString('2 articles dans Culture', $html);
        self::assertStringContainsString('noindex', $html);

        $this->client->request('GET', '/articles', ['rubrique' => 'inconnue']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('3 articles', (string) $this->client->getResponse()->getContent(), 'slug inconnu : pas de filtre');
    }

    public function testBannerOfTheCategoryPlacementIsShownWithItsLabel(): void
    {
        $society = $this->category('societe', 'Société');
        $this->article('Un article', $society);

        $this->client->request('GET', '/articles');
        self::assertStringNotContainsString('bb-banner', (string) $this->client->getResponse()->getContent(), 'sans publicité, pas de bandeau');

        $banner = (new HomeBanner())->setTitle('Pub liste')->setAdvertiser('ACME')->setImageUrl('/uploads/images/pub.webp')->setPlacement(AdPlacement::CategoryPage->value);
        $this->em()->persist($banner);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/articles');
        self::assertCount(1, $crawler->filter('.bb-grid-ad .bb-banner--inline'));
        self::assertSelectorTextContains('.bb-banner-label', 'Publicité');
    }

    public function testSitemapAndFooterLinkToThePage(): void
    {
        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/articles</loc>', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/articles');
        self::assertGreaterThan(0, $crawler->filter('.bb-footer a[href="/articles"]')->count());
    }

    public function testHomeExplorerListLinksToTheArchive(): void
    {
        $this->em()->persist((new HomeSection())->setType(HomeSectionType::LatestNews)->setPosition(0)->setEnabled(true));
        $this->article('Un article du fil', $this->category('societe', 'Société'));

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('.bb-explore-list a[href="/articles"]');
        self::assertCount(1, $link);
        self::assertStringContainsString('Tous les articles', $link->text());
    }

    public function testLinkPreviewBotsMayFetchUploadsButOthersMayNot(): void
    {
        $this->client->request('GET', '/robots.txt');
        $robots = (string) $this->client->getResponse()->getContent();

        // Sans cela X (Twitterbot) n'affiche pas l'image de la carte : elle est dans /uploads/social.
        [$previewGroup, $defaultGroup] = explode("\n\nUser-agent: *\n", $robots);
        foreach (['Twitterbot', 'facebookexternalhit', 'LinkedInBot', 'WhatsApp'] as $bot) {
            self::assertStringContainsString('User-agent: '.$bot."\n", $previewGroup);
        }
        self::assertStringContainsString('Allow: /uploads/', $previewGroup);
        self::assertStringContainsString('Disallow: /admin', $previewGroup, "un robot nommé n'applique que son groupe");

        self::assertStringContainsString('Disallow: /uploads', $defaultGroup, "les autres robots n'indexent toujours pas /uploads");
        self::assertStringContainsString('Disallow: /admin', $defaultGroup);
        self::assertStringContainsString('Sitemap: ', $defaultGroup);
    }

    private function category(string $slug, string $name): Category
    {
        $category = (new Category())->setName($name)->setSlug($slug)->setColor('#0B6E4F');
        $this->em()->persist($category);
        $this->em()->flush();

        return $category;
    }

    private function article(string $title, Category $category, ArticleStatus $status = ArticleStatus::Published, int $publishedAgo = 1, ?Category $extra = null, string $content = '<p>Texte de l\'article.</p>'): Article
    {
        $article = (new Article())
            ->setTitle($title)
            ->setSlug('article-'.++$this->serial.'-'.bin2hex(random_bytes(3)))
            ->setContent($content)
            ->setStatus($status)
            ->setPublishedAt(new \DateTimeImmutable('-'.$publishedAgo.' minutes'))
            ->setCategory($category)
            ->setAuthor($this->author);
        if (null !== $extra) {
            $article->addExtraCategory($extra);
        }
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
