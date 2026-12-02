<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\HomeSectionType;
use App\Entity\HomeSection;
use App\Entity\Recap;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Conseil des ministres, de bout en bout, sur la base de test (suffixe
 * « _test »). Préparer une fois :
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test -n
 */
final class CouncilMeetingTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    /** @var list<string> fichiers téléversés pendant le test, à supprimer */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['council_meeting', 'article_document', 'document', 'article', 'recap', 'home_section', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $this->em()->persist($category);
        $author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        $this->em()->persist($author);
        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);

        foreach ([HomeSectionType::LatestNews, HomeSectionType::Recap] as $position => $type) {
            $this->em()->persist((new HomeSection())->setType($type)->setPosition($position)->setEnabled(true));
        }

        $recap = (new Recap())->setTitle('Récap du jour')->setContent('Texte')->setVideoUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ')->setSlug('recap-du-jour')->setStatus(ArticleStatus::Published)->setPublishedAt(new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($recap);
        $this->em()->flush();

        // Un article publié alimente le bandeau « En continu ».
        $this->persistArticle('Article du bandeau', ArticleStatus::Published, null);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testAdminCreatesCouncilWithReportAndItShowsOnHome(): void
    {
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Enregistrer')->form([
            'council_meeting_admin[meetingDate]' => '2026-12-02',
            'council_meeting_admin[summary]' => 'Les ministres ont adopté trois décrets.',
            'council_meeting_admin[status]' => 'published',
        ]);
        $form['council_meeting_admin[reportFile]']->upload($this->pdf());
        $this->client->submit($form);

        self::assertResponseRedirects();
        $council = $this->council();
        self::assertSame('Conseil des ministres du mercredi 2 décembre 2026', $council->getTitle(), 'titre généré depuis la date');
        self::assertSame('conseil-des-ministres-du-mercredi-2-decembre-2026', $council->getSlug());
        self::assertTrue($council->isPublished());
        self::assertNotNull($council->getPublishedAt());
        self::assertNotNull($council->getReport(), 'le compte rendu est enregistré dans la documenthèque');
        $this->files[] = \dirname(__DIR__).'/public'.$council->getReport()->getFilePath();

        // Sans compte rendu, la création est refusée.
        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        $form = $crawler->selectButton('Enregistrer')->form([
            'council_meeting_admin[meetingDate]' => '2026-12-09',
        ]);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->em()->getRepository(CouncilMeeting::class)->count([]));

        // Publié à l'instant : juste après le bandeau, avant « Récap », et pas deux fois.
        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringContainsString('bb-council--fresh', $html);
        self::assertStringContainsString('/documents/'.$council->getReport()->getSlug(), $html);
        self::assertStringContainsString('Télécharger le compte rendu', $html);
        self::assertSame('', trim(strip_tags($this->between($html, '</section>', 'id="conseil-des-ministres"', strpos($html, 'bb-ticker')))), 'juste après le bandeau « En continu »');
    }

    public function testCouncilMovesAboveRecapAfterOneWeek(): void
    {
        $id = $this->persistCouncil('-8 days')->getId();

        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringNotContainsString('bb-council--fresh', $html);
        $councilPos = strpos($html, 'id="conseil-des-ministres"');
        $recapPos = strpos($html, 'id="recap"');
        self::assertNotFalse($recapPos);
        self::assertLessThan($recapPos, $councilPos, 'au-dessus de la section Récap');
        self::assertGreaterThan(strpos($html, 'bb-ticker'), $councilPos);

        // Frais : juste après le bandeau « En continu » (avant « Le fil » comme avant « Récap »).
        $this->em()->find(CouncilMeeting::class, $id)->setPublishedAt(new \DateTimeImmutable('-6 days'));
        $this->em()->flush();
        $html = $this->home();
        self::assertStringContainsString('bb-council--fresh', $html);
    }

    public function testDraftOrReportlessCouncilIsHidden(): void
    {
        $council = $this->persistCouncil('-1 day');
        $council->setStatus(ArticleStatus::Draft);
        $this->em()->flush();

        self::assertStringNotContainsString('conseil-des-ministres', $this->home());
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseStatusCodeSame(404);
    }

    public function testPublicPageListsAssociatedPublishedArticlesAndDownload(): void
    {
        $council = $this->persistCouncil('-1 day');
        $published = $this->persistArticle('Article rattaché publié', ArticleStatus::Published, $council);
        $this->persistArticle('Article rattaché brouillon', ArticleStatus::Draft, $council);
        $this->persistArticle('Article sans conseil', ArticleStatus::Published, null);

        $this->em()->clear();
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($published->getTitle(), $html);
        // Titre sur deux lignes : le libellé, puis la date.
        self::assertMatchesRegularExpression('#<h1[^>]*>\s*<span>Conseil des ministres</span>\s*<span[^>]*><time[^>]*>du mercredi 25 novembre 2026</time></span>\s*</h1>#', $html);
        self::assertStringNotContainsString('Article rattaché brouillon', $html);
        self::assertStringNotContainsString('Article sans conseil', $html);
        self::assertStringContainsString('/documents/'.$council->getReport()->getSlug(), $html);

        $this->client->request('GET', '/conseil-des-ministres');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($council->getTitle(), (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/conseil-des-ministres/'.$council->getSlug(), (string) $this->client->getResponse()->getContent());
    }

    public function testAdminCanCreateArticleLinkedToCouncil(): void
    {
        $council = $this->persistCouncil('-1 day');
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/articles/new?conseil='.$council->getId());
        self::assertResponseIsSuccessful();
        self::assertSame((string) $council->getId(), $crawler->filter('select[name="article_admin[councilMeeting]"] option[selected]')->attr('value'));

        $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('conseil='.$council->getId(), (string) $this->client->getResponse()->getContent());
    }

    /** Le HTML entre le premier $from après $offset et le premier $to après lui. */
    private function between(string $html, string $from, string $to, int|false $offset): string
    {
        $start = strpos($html, $from, (int) $offset) + \strlen($from);

        return substr($html, $start, strpos($html, $to, $start) - $start);
    }

    private function home(): string
    {
        // Repart d'un état neuf, comme une vraie requête (collections non chargées).
        $this->em()->clear();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function persistCouncil(string $publishedAgo): CouncilMeeting
    {
        $document = (new \App\Entity\Document())->setName('Compte rendu test')->setSlug('compte-rendu-test')->setFilePath('/uploads/documents/absent.pdf')->setMimeType('application/pdf')->setSize(2048);
        $this->em()->persist($document);

        $council = (new CouncilMeeting())
            ->setSlug('conseil-25-novembre')
            ->setMeetingDate(new \DateTimeImmutable('2026-11-25'))
            ->setSummary('Résumé du conseil.')
            ->setReport($document)
            ->setStatus(ArticleStatus::Published)
            ->setPublishedAt(new \DateTimeImmutable($publishedAgo));
        $this->em()->persist($council);
        $this->em()->flush();

        return $council;
    }

    private function persistArticle(string $title, ArticleStatus $status, ?CouncilMeeting $council): Article
    {
        $article = (new Article())
            ->setTitle($title)->setSlug(strtolower(str_replace(' ', '-', $title)))->setContent('Contenu')
            ->setCategory($this->em()->getRepository(Category::class)->findOneBy([]))
            ->setAuthor($this->em()->getRepository(Author::class)->findOneBy([]))
            ->setStatus($status)->setPublishedAt(new \DateTimeImmutable('-2 hours'))
            ->setCouncilMeeting($council);
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    private function council(): CouncilMeeting
    {
        $this->em()->clear();

        return $this->em()->getRepository(CouncilMeeting::class)->findOneBy([]);
    }

    /** L'administration passe par l'authentification HTTP Basic (pare-feu sans état). */
    private function asAdmin(): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    private function pdf(): UploadedFile
    {
        $path = sys_get_temp_dir().'/compte-rendu-'.bin2hex(random_bytes(4)).'.pdf';
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        $this->files[] = $path;

        return new UploadedFile($path, 'compte-rendu.pdf', 'application/pdf', null, true);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
