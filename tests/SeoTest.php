<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\ArticleType;
use App\Entity\Tag;
use App\Service\SeoMetadataGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Référencement : robots.txt, JSON-LD des articles, sitemap Google News,
 * textes alternatifs, coupe des titres et descriptions sur un mot entier.
 */
final class SeoTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $serial = 0;
    private Author $author;
    private Category $category;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ad_event', 'article_revision', 'article_document', 'article_tag', 'article_extra_category', 'article', 'author', 'category', 'tag'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $this->author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        $this->category = (new Category())->setName('Économie')->setSlug('economie')->setColor('#0B6E4F');
        $this->em()->persist($this->author);
        $this->em()->persist($this->category);
        $this->em()->flush();
    }

    public function testRobotsLetEveryCrawlerSeeTheImages(): void
    {
        $this->client->request('GET', '/robots.txt');
        $robots = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString("User-agent: *\nDisallow: /admin\n", $robots);
        self::assertStringNotContainsString('/uploads', $robots, 'Google doit voir les couvertures (Images, Discover)');
        self::assertStringContainsString('Sitemap: http://localhost/sitemap.xml', $robots);
        self::assertStringContainsString('Sitemap: http://localhost/news-sitemap.xml', $robots);
    }

    public function testArticlePageCarriesNewsArticleBreadcrumbAndDates(): void
    {
        $tag = (new Tag())->setName('Port de Cotonou')->setSlug('port-de-cotonou');
        $this->em()->persist($tag);
        $article = $this->article('Le port de Cotonou bat un record de trafic', cover: '/uploads/images/port.webp');
        $article->addTag($tag);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/article/'.$article->getSlug());
        self::assertResponseIsSuccessful();

        $graph = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: \JSON_THROW_ON_ERROR)['@graph'];
        $types = array_column($graph, '@type');
        self::assertSame(['NewsArticle', 'NewsMediaOrganization', 'BreadcrumbList'], $types);

        [$news, $organization, $breadcrumb] = $graph;
        self::assertSame('Le port de Cotonou bat un record de trafic', $news['headline']);
        self::assertSame('http://localhost/uploads/images/port.webp', $news['image'][0], 'adresse absolue');
        self::assertSame($article->getPublishedAt()->format(\DATE_ATOM), $news['datePublished']);
        self::assertArrayHasKey('dateModified', $news);
        self::assertSame([['@type' => 'Person', 'name' => 'Awa Test']], $news['author']);
        self::assertSame($organization['@id'], $news['publisher']['@id']);
        self::assertStringStartsWith('http://', $organization['logo']['url']);
        self::assertSame('Économie', $news['articleSection']);
        self::assertSame('Port de Cotonou', $news['keywords']);
        self::assertSame('http://localhost/article/'.$article->getSlug(), $news['mainEntityOfPage']);

        self::assertSame(['Accueil', 'Économie', 'Le port de Cotonou bat un record de trafic'], array_column($breadcrumb['itemListElement'], 'name'));
        self::assertSame([1, 2, 3], array_column($breadcrumb['itemListElement'], 'position'));
        self::assertSame('http://localhost/rubrique/economie', $breadcrumb['itemListElement'][1]['item'] ?? null);

        self::assertSame($article->getPublishedAt()->format('c'), $crawler->filter('meta[property="article:published_time"]')->attr('content'));
        self::assertSame('Économie', $crawler->filter('meta[property="article:section"]')->attr('content'));
        self::assertSame('Port de Cotonou', $crawler->filter('meta[property="article:tag"]')->attr('content'));
        self::assertSame($article->getPublishedAt()->format('c'), $crawler->filter('.bb-article-byline time')->attr('datetime'));
        self::assertSame('Le port de Cotonou bat un record de trafic', $crawler->filter('img[src="/uploads/images/port.webp"]')->first()->attr('alt'));
    }

    public function testSponsoredArticleIsDeclaredAsAdvertiserContent(): void
    {
        $article = $this->article('Une banque ouvre une agence', type: ArticleType::Sponsored);

        $crawler = $this->client->request('GET', '/article/'.$article->getSlug());
        $graph = json_decode($crawler->filter('script[type="application/ld+json"]')->text(), true, flags: \JSON_THROW_ON_ERROR)['@graph'];
        self::assertSame('AdvertiserContentArticle', $graph[0]['@type']);
    }

    public function testNewsSitemapListsOnlyRecentEditorialArticles(): void
    {
        $fresh = $this->article('Conseil des ministres : les décisions & nominations', publishedAgo: '-2 hours');
        $this->article('Vieil article', publishedAgo: '-3 days');
        $this->article('Brouillon du jour', status: ArticleStatus::Draft, publishedAgo: '-1 hour');
        $this->article('Publi-reportage du jour', type: ArticleType::Sponsored, publishedAgo: '-1 hour');

        $this->client->request('GET', '/news-sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/xml; charset=UTF-8');
        $xml = (string) $this->client->getResponse()->getContent();

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml), 'XML bien formé');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xpath->registerNamespace('n', 'http://www.google.com/schemas/sitemap-news/0.9');

        $locations = array_map(static fn (\DOMNode $n) => $n->textContent, iterator_to_array($xpath->query('//s:url/s:loc')));
        self::assertSame(['http://localhost/article/'.$fresh->getSlug()], $locations);
        self::assertSame('Conseil des ministres : les décisions & nominations', $xpath->query('//n:title')->item(0)->textContent);
        self::assertSame('fr', $xpath->query('//n:publication/n:language')->item(0)->textContent);
        self::assertSame($fresh->getPublishedAt()->format('c'), $xpath->query('//n:publication_date')->item(0)->textContent);
    }

    public function testTitlesAndDescriptionsStopOnAWholeWord(): void
    {
        $description = 'Les 18 restaurants aménagés par l\'État sur la Route des Pêches ont trouvé preneurs. La commission chargée de leur commercialisation a publié le 22 décembre 2026 la liste provisoire.';
        $cut = SeoMetadataGenerator::shorten($description, 155);
        self::assertLessThanOrEqual(155, mb_strlen($cut));
        self::assertSame('Les 18 restaurants aménagés par l\'État sur la Route des Pêches ont trouvé preneurs. La commission chargée de leur commercialisation a publié le 22…', $cut);

        $title = 'Route des Pêches : la liste provisoire des attributaires des 18 restaurants de l\'État est publiée';
        self::assertSame('Route des Pêches : la liste provisoire des attributaires…', SeoMetadataGenerator::shorten($title, 60));

        self::assertSame('Phrase complète.', SeoMetadataGenerator::shorten('Phrase complète. Et la suite qui dépasse', 18), 'une phrase finie se passe de points de suspension');
        self::assertSame('Court', SeoMetadataGenerator::shorten('Court', 60));
        self::assertSame('Anticonstitutionnel…', SeoMetadataGenerator::shorten('Anticonstitutionnellement', 20), 'un mot démesuré est coupé faute de mieux');

        $seo = new SeoMetadataGenerator();
        self::assertSame('Un paragraphe. Un autre & fin.', $seo->metaDescription('<p>Un paragraphe.</p><p>Un&nbsp;autre &amp; fin.</p>'));
    }

    public function testRefreshCommandRecutsOnlyGeneratedValues(): void
    {
        $content = '<p>Les 18 restaurants aménagés par l\'État sur la Route des Pêches ont trouvé preneurs. La commission chargée de leur commercialisation a publié le 22 décembre 2026 la liste provisoire.</p>';
        $title = 'Route des Pêches : la liste provisoire des attributaires des 18 restaurants de l\'État est publiée';

        $generated = $this->article($title, content: $content);
        $manual = $this->article($title, content: $content);
        $connection = $this->em()->getConnection();
        // L'ancienne règle coupait au caractère près.
        $connection->update('article', [
            'meta_title' => 'Route des Pêches : la liste provisoire des attributaires de…',
            'meta_description' => 'Les 18 restaurants aménagés par l\'État sur la Route des Pêches ont trouvé preneurs. La commission chargée de leur commercialisation a publié le 22 décembre 202…',
        ], ['id' => $generated->getId()]);
        $connection->update('article', ['meta_title' => 'Titre écrit à la main', 'meta_description' => 'Description écrite à la main…'], ['id' => $manual->getId()]);
        $updatedAt = $connection->fetchOne('SELECT updated_at FROM article WHERE id = ?', [$generated->getId()]);

        $command = new CommandTester((new Application(self::$kernel))->find('app:seo:refresh-meta'));
        $command->execute(['--dry-run' => true]);
        self::assertSame('Route des Pêches : la liste provisoire des attributaires de…', $connection->fetchOne('SELECT meta_title FROM article WHERE id = ?', [$generated->getId()]));

        $command->execute([]);
        $command->assertCommandIsSuccessful();
        $row = $connection->fetchAssociative('SELECT meta_title, meta_description, updated_at FROM article WHERE id = ?', [$generated->getId()]);
        self::assertSame('Route des Pêches : la liste provisoire des attributaires…', $row['meta_title']);
        self::assertStringEndsWith('publié le 22…', $row['meta_description']);
        self::assertSame($updatedAt, $row['updated_at'], 'la date de modification ne bouge pas');

        $untouched = $connection->fetchAssociative('SELECT meta_title, meta_description FROM article WHERE id = ?', [$manual->getId()]);
        self::assertSame(['meta_title' => 'Titre écrit à la main', 'meta_description' => 'Description écrite à la main…'], $untouched);
    }

    private function article(
        string $title,
        ArticleStatus $status = ArticleStatus::Published,
        string $publishedAgo = '-10 minutes',
        ArticleType $type = ArticleType::Editorial,
        ?string $cover = null,
        string $content = '<p>Texte de l\'article.</p>',
    ): Article {
        $article = (new Article())
            ->setTitle($title)
            ->setSlug('article-'.++$this->serial.'-'.bin2hex(random_bytes(3)))
            ->setContent($content)
            ->setStatus($status)
            ->setType($type)
            ->setPublishedAt(new \DateTimeImmutable($publishedAgo))
            ->setCategory($this->category)
            ->setCoverImage($cover)
            ->setAuthor($this->author);
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
