<?php

namespace App\Tests;

use App\Entity\Announcement;
use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\CouncilMeeting;
use App\Entity\Document;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\Enum\ArticleStatus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Page publique « Documenthèque », sur la base de test (suffixe « _test »).
 */
final class DocumentLibraryPageTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['council_appointment', 'council_meeting', 'article_document', 'document', 'article', 'ad_event', 'announcement', 'media', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();
    }

    public function testListsOnlyPublicDocuments(): void
    {
        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN'])->setPassword('x');
        array_map($this->em()->persist(...), [$category, $author, $admin]);

        $this->document('Document libre');
        $published = $this->document('Annexe publiée');
        $draft = $this->document('Annexe en brouillon');
        $trashed = $this->document('Annexe à la corbeille');
        foreach ([[$published, ArticleStatus::Published, null], [$draft, ArticleStatus::Draft, null], [$trashed, ArticleStatus::Published, new \DateTimeImmutable()]] as $i => [$document, $status, $deletedAt]) {
            $this->em()->persist((new Article())
                ->setTitle('Article '.$i)->setSlug('article-'.$i)->setContent('Contenu')
                ->setCategory($category)->setAuthor($author)
                ->setStatus($status)->setPublishedAt(new \DateTimeImmutable('-1 hour'))
                ->setDeletedAt($deletedAt)
                ->addDocument($document));
        }

        foreach (['2026-11-25' => [ArticleStatus::Published, 'Décisions publiées'], '2026-12-02' => [ArticleStatus::Draft, 'Décisions en préparation']] as $date => [$status, $name]) {
            $this->em()->persist((new CouncilMeeting())
                ->setSlug('conseil-'.$date)->setMeetingDate(new \DateTimeImmutable($date))
                ->setStatus($status)->setPublishedAt(new \DateTimeImmutable('-1 hour'))
                ->setDecisions($this->document($name)));
        }

        $announcement = (new Announcement())
            ->setCategory(AnnouncementCategory::Job)
            ->setTitle('Offre avec fiche de poste')
            ->setOrganization('Organisation test')
            ->setDescription('Description de test suffisamment longue pour être valide.')
            ->setDocument('/uploads/documents/fiche.pdf')
            ->setDurationDays(30);
        $announcement->publishByStaff($admin, new \DateTimeImmutable('-1 day'));
        $this->em()->persist($announcement);
        $this->em()->flush();
        $this->em()->clear();

        $this->client->request('GET', '/documentheque');
        self::assertResponseIsSuccessful();
        $list = $this->client->getCrawler()->filter('.bb-library .bb-docs-list')->text();

        foreach (['Document libre', 'Annexe publiée', 'Décisions publiées', 'Offre avec fiche de poste'] as $visible) {
            self::assertStringContainsString($visible, $list);
        }
        foreach (['Annexe en brouillon', 'Annexe à la corbeille', 'Décisions en préparation'] as $hidden) {
            self::assertStringNotContainsString($hidden, $list);
        }
        self::assertSelectorExists('.bb-nav a[href="/documentheque"][aria-current="page"]');

        $this->client->request('GET', '/documentheque?q=decisions');
        self::assertSelectorCount(1, '.bb-library-item');
        self::assertSelectorTextContains('.bb-library-item', 'Décisions publiées');

        $this->client->request('GET', '/documentheque?rubrique=annonces&page=99');
        self::assertSelectorCount(1, '.bb-library-item');
        self::assertSelectorTextContains('.bb-library-item', 'Offre avec fiche de poste');
    }

    public function testEmptyLibrary(): void
    {
        $this->client->request('GET', '/documentheque');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bb-empty', 'Aucun document publié');
    }

    public function testTruncatedDocumentLinkRedirectsToTheOnlyMatchingDocument(): void
    {
        $this->document('Code de la route', 'nouvelle-loi-sur-le-code-de-la-route-loi-n-2026-18');
        $this->document('Budget', 'loi-de-finances-2027');
        $this->em()->flush();

        foreach (['/documents/nouvelle-loi-sur-le-', '/documents/nouvelle', '/documents/nouvelle-loi-sur-le-code-de-la-route-loi-n-2026-18).'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/documents/nouvelle-loi-sur-le-code-de-la-route-loi-n-2026-18', 301, $url);
        }
    }

    public function testTruncatedDocumentLinkIsNotFoundWhenAmbiguousOrHidden(): void
    {
        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        array_map($this->em()->persist(...), [$category, $author]);

        $this->document('Décret A', 'decret-2026-001');
        $this->document('Décret B', 'decret-2026-002');
        $this->em()->persist((new Article())
            ->setTitle('Brouillon')->setSlug('brouillon')->setContent('Contenu')
            ->setCategory($category)->setAuthor($author)
            ->setStatus(ArticleStatus::Draft)
            ->addDocument($this->document('Annexe cachée', 'annexe-confidentielle')));
        $this->em()->flush();

        foreach (['/documents/decret-2026', '/documents/annexe', '/documents/inconnu'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    private function document(string $name, ?string $slug = null): Document
    {
        $document = (new Document())->setName($name)->setSlug($slug ?? 'doc-'.bin2hex(random_bytes(6)))->setFilePath('/uploads/documents/absent.pdf')->setMimeType('application/pdf')->setSize(2048);
        $this->em()->persist($document);

        return $document;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
